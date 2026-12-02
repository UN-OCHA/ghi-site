<?php

namespace Drupal\ghi_plans;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\ghi_plans\ApiObjects\Attachments\CaseloadAttachmentInterface;
use Drupal\ghi_plans\ApiObjects\Facts\GhoFact;
use Drupal\ghi_plans\ApiObjects\PlanEntityInterface;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentPrototypeQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\GhoFactQuery;
use Drupal\ghi_plans\ValueObject\PlanMetricValues;
use Drupal\hpc_api\Query\FabricQueryManager;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Resolves plan-level metrics without exposing source-specific storage.
 *
 * Source-selectable metrics are read only from their configured source.
 * Prioritized metrics can explicitly override the general plan source, while
 * funding always comes from the FTS-backed fields on the imported plan.
 */
class PlanMetricResolver {

  /**
   * The attachment query.
   */
  private AttachmentQuery $attachmentQuery;

  /**
   * The attachment prototype query.
   */
  private AttachmentPrototypeQuery $attachmentPrototypeQuery;

  /**
   * The GHO fact query.
   */
  private GhoFactQuery $ghoFactQuery;

  /**
   * Constructs the plan metric resolver.
   */
  public function __construct(FabricQueryManager $fabric_query_manager, private readonly PlanPublication $publication, private readonly AccountProxyInterface $currentUser) {
    $this->attachmentQuery = $fabric_query_manager->createInstance('attachment');
    $this->attachmentPrototypeQuery = $fabric_query_manager->createInstance('attachment_prototype');
    $this->ghoFactQuery = $fabric_query_manager->createInstance('gho_fact');
  }

  /**
   * Resolves metrics for imported plans using each plan's configured source.
   *
   * GHO values prefer Adjusted within the selected revision, with a Full
   * fallback per metric and location. The same requirements therefore apply
   * to displayed figures, funding coverage and cross-plan totals.
   *
   * @param \Drupal\ghi_plans\Entity\Plan[] $plans
   *   Plan entities keyed by Fabric plan ID.
   * @param string|null $source_override
   *   An optional component-level source pin. NULL uses each plan's setting.
   * @param string|null $revision_override
   *   A revision for a GHO source pin. Missing or invalid pins use Auto.
   *
   * @return \Drupal\ghi_plans\ValueObject\PlanMetricValues[]
   *   Metric sets keyed by Fabric plan ID.
   */
  public function resolve(array $plans, ?string $source_override = NULL, ?string $revision_override = NULL): array {
    return $this->resolveBySource($this->filterPublishedPlans($plans, $source_override), $source_override, $revision_override);
  }

  /**
   * Resolves metrics for a total that aggregates multiple plans.
   *
   * Country Module values are unchanged. GHO values use their Adjusted
   * aggregation when available so overlapping plans are not counted twice,
   * and fall back to Full when Fabric provides no Adjusted value.
   *
   * @param \Drupal\ghi_plans\Entity\Plan[] $plans
   *   Plan entities keyed by Fabric plan ID.
   * @param string|null $source_override
   *   An optional component-level source pin. NULL uses each plan's setting.
   * @param string|null $revision_override
   *   A revision for a GHO source pin. Missing or invalid pins use Auto.
   *
   * @return \Drupal\ghi_plans\ValueObject\PlanMetricValues[]
   *   Metric sets keyed by Fabric plan ID.
   */
  public function resolveForAggregation(array $plans, ?string $source_override = NULL, ?string $revision_override = NULL): array {
    return $this->resolve($plans, $source_override, $revision_override);
  }

  /**
   * Resolves draft data only for the protected GHO-year administration screen.
   *
   * This explicit API avoids a request-wide bypass that could contaminate
   * public render caches, downloads or other blocks in the same request.
   *
   * @param \Drupal\ghi_plans\Entity\Plan[] $plans
   *   Plans keyed by Fabric ID, all belonging to the year being previewed.
   * @param string|null $source_override
   *   A source pin, or NULL to retain configured standard/prioritized sources.
   * @param bool $for_aggregation
   *   Whether to use public Adjusted values instead of Full inventory values.
   *
   * @return \Drupal\ghi_plans\ValueObject\PlanMetricValues[]
   *   Resolved values keyed by Fabric plan ID.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the account lacks permission to inspect unpublished GHO data.
   */
  public function resolveForPreview(array $plans, ?string $source_override = NULL, bool $for_aggregation = FALSE): array {
    if (!$this->currentUser->hasPermission('manage gho publication')) {
      throw new AccessDeniedHttpException();
    }
    return $this->resolveBySource($plans, $source_override, NULL, $for_aggregation);
  }

  /**
   * Filters whole entries before querying data from either metric source.
   */
  private function filterPublishedPlans(array $plans, ?string $source_override): array {
    return array_filter($plans, fn (Plan $plan): bool => $this->publication->isAllowed($plan, $source_override));
  }

  /**
   * Resolves metrics from the selected source.
   */
  private function resolveBySource(array $plans, ?string $source_override, ?string $revision_override, bool $prefer_adjusted = TRUE): array {
    // GHO pins select a revision independently of each plan. Missing or
    // obsolete settings use Auto; other sources keep the override inactive.
    if ($source_override !== Plan::DATA_SOURCE_GHO) {
      $revision_override = NULL;
    }
    elseif (!isset(Plan::getGhoRevisionOptions()[$revision_override ?? ''])) {
      $revision_override = Plan::GHO_REVISION_AUTO;
    }
    $plans_by_source = [];
    foreach ($plans as $plan_id => $plan) {
      $source = $source_override ?? $plan->getPlanDataSource();
      $plans_by_source[$source][$plan_id] = $plan;
    }
    $resolved = $this->resolvePlanData($plans_by_source[Plan::DATA_SOURCE_PLAN] ?? []) + $this->resolveGhoData($plans_by_source[Plan::DATA_SOURCE_GHO] ?? [], $revision_override, $prefer_adjusted);
    if ($source_override !== NULL) {
      // A component-level override intentionally pins every metric to one
      // source and therefore takes precedence over plan-level exceptions.
      return $resolved;
    }

    $prioritized_plans_by_source = [];
    foreach ($plans as $plan_id => $plan) {
      $source = $plan->getEffectivePrioritizedDataSource();
      if ($source !== $plan->getPlanDataSource()) {
        $prioritized_plans_by_source[$source][$plan_id] = $plan;
      }
    }
    $prioritized = $this->resolvePlanData($prioritized_plans_by_source[Plan::DATA_SOURCE_PLAN] ?? []) + $this->resolveGhoData($prioritized_plans_by_source[Plan::DATA_SOURCE_GHO] ?? [], prefer_adjusted: $prefer_adjusted);
    foreach ($prioritized as $plan_id => $prioritized_values) {
      if (isset($resolved[$plan_id])) {
        $resolved[$plan_id] = $this->mergePrioritizedMetrics($resolved[$plan_id], $prioritized_values);
      }
    }
    return $resolved;
  }

  /**
   * Resolves caseload attachments and imported plan financial metrics.
   */
  private function resolvePlanData(array $plans): array {
    if (empty($plans)) {
      return [];
    }
    $plan_ids = array_keys($plans);
    // Caseload value extraction depends on attachment prototypes. Preload them
    // once for the complete plan set before hydrating the attachments.
    $this->attachmentPrototypeQuery->getDataPrototypesForPlans($plan_ids, FALSE);
    $attachments = $this->attachmentQuery->getAttachmentsByObject(PlanEntityInterface::ENTITY_TYPE_PLAN, $plan_ids, 'caseload');
    $caseloads_by_plan = [];
    foreach ($attachments as $attachment) {
      if ($attachment instanceof CaseloadAttachmentInterface) {
        $caseloads_by_plan[$attachment->getPlanId()][$attachment->id()] = $attachment;
      }
    }

    $resolved = [];
    foreach ($plans as $plan_id => $plan) {
      $caseloads = $caseloads_by_plan[$plan_id] ?? [];
      $caseload = $plan->getPlanCaseload($caseloads);
      $requirements = $plan->getRequirements();
      // The plan tag also covers an empty result so adding the first remote
      // caseload invalidates consumers that previously rendered no data.
      $cache_tags = ['plan_id:' . $plan_id];
      if ($caseload) {
        $cache_tags = Cache::mergeTags($cache_tags, $caseload->getValueCacheTags());
      }
      $values = array_filter([
        'total_population' => $caseload?->getCaseloadValue('total_population', 'Population'),
        'in_need' => $caseload?->getCaseloadValue('in_need'),
        'target' => $caseload?->getCaseloadValue('target'),
        'prioritized_target' => $caseload?->getCaseloadValue('prioritized_target'),
        'expected_reach' => $caseload?->getCaseloadValue('expected_reach', 'Expected Reach'),
        'latest_reach' => $caseload?->getCaseloadValue('latest_reach') ?? $caseload?->getCaseloadValue('cumulative_reach'),
        'requirements' => $requirements,
        'prioritized_requirements' => $caseload?->getCaseloadValue('prioritized_requirements'),
        'original_requirements' => $plan->getOriginalRequirements(),
      ], fn ($value) => $value !== NULL);
      $source_values_available = !empty($values);
      $values += $this->getFtsFundingValues($plan);
      $resolved[$plan_id] = new PlanMetricValues(Plan::DATA_SOURCE_PLAN, $values, $caseloads, $cache_tags, $source_values_available);
    }
    return $resolved;
  }

  /**
   * Replaces prioritized values without falling back to the general source.
   */
  private function mergePrioritizedMetrics(PlanMetricValues $base, PlanMetricValues $prioritized): PlanMetricValues {
    return $base->withMetricOverrides($prioritized, Plan::PRIORITIZED_METRICS);
  }

  /**
   * Resolves the selected revision of plan-level GHO facts.
   */
  private function resolveGhoData(array $plans, ?string $revision_override = NULL, bool $prefer_adjusted = TRUE): array {
    if (empty($plans)) {
      return [];
    }
    $facts_by_plan = $this->ghoFactQuery->getFactsForPlans(array_keys($plans));
    $resolved = [];
    foreach ($plans as $plan_id => $plan) {
      $revision = $revision_override ?? $plan->getGhoRevision();
      // Plan-level consumers exclude sector breakdowns. Location breakdowns
      // are retained here because they form the total when Fabric does not
      // provide a location-neutral row.
      $facts = array_filter($facts_by_plan[$plan_id] ?? [], fn (GhoFact $fact): bool => $fact->getSectorId() === NULL && $fact->getValue() !== NULL);
      $values = $this->selectRevisionFactValues($facts, $revision, $prefer_adjusted);
      // Funding is authoritative in FTS even if Fabric exposes a GHO fact with
      // the same metric name. Never treat that fact as a fallback.
      unset($values['funding'], $values['outside_funding']);
      $source_values_available = !empty($values);
      $values += $this->getFtsFundingValues($plan);
      $dates = array_filter(array_map(fn (GhoFact $fact): ?string => $fact->getAsOfDate(), $facts));
      $resolved[$plan_id] = new PlanMetricValues(Plan::DATA_SOURCE_GHO, $values, cacheTags: ['plan_id:' . $plan_id], sourceValuesAvailable: $source_values_available, sourceAsOfDate: $dates ? max($dates) : NULL);
    }
    return $resolved;
  }

  /**
   * Selects explicit revisions or the first available revision for each metric.
   *
   * Automatic selection resolves complete metric totals within each revision;
   * it never combines location rows from different revisions. Full values
   * determine availability for both plan rows and aggregates so they select
   * the same revision, with Adjusted values used only within that revision.
   */
  private function selectRevisionFactValues(array $facts, string $revision, bool $prefer_adjusted): array {
    if ($revision !== Plan::GHO_REVISION_AUTO) {
      $selected_facts = array_filter($facts, fn (GhoFact $fact): bool => $fact->getRevisionState()?->getReferenceCode() === $revision);
      return $this->selectCurrentFactValues($selected_facts, $prefer_adjusted);
    }

    $values = [];
    $selected_metrics = [];
    foreach (Plan::GHO_REVISION_PRIORITY as $reference_code) {
      $revision_facts = array_filter($facts, fn (GhoFact $fact): bool => $fact->getRevisionState()?->getReferenceCode() === $reference_code);
      $full_values = $this->selectCurrentFactValues($revision_facts, FALSE);
      $available_metrics = array_diff_key($full_values, $selected_metrics);
      $selected_metrics += $available_metrics;
      $revision_values = $prefer_adjusted ? $this->selectCurrentFactValues($revision_facts, TRUE) : $full_values;
      $values += array_intersect_key($revision_values, $available_metrics);
    }
    return $values;
  }

  /**
   * Gets the canonical FTS-backed funding values stored on a plan.
   */
  private function getFtsFundingValues(Plan $plan): array {
    $funding = $plan->getTotalFunding();
    $overall_funding = $plan->getOverallFunding();
    return array_filter([
      'funding' => $funding,
      'outside_funding' => $overall_funding !== NULL && $funding !== NULL ? $overall_funding - $funding : NULL,
    ], fn ($value) => $value !== NULL);
  }

  /**
   * Selects one current plan total for each metric.
   *
   * Public metrics prefer Adjusted facts and fall back to Full only when
   * Adjusted is absent. An explicit Adjusted zero is therefore retained.
   * Full-only selection supports the source inventory preview and determines
   * revision eligibility.
   * Within either aggregation, a location-neutral row is the plan total;
   * otherwise non-overlapping location rows are summed.
   */
  private function selectCurrentFactValues(array $facts, bool $prefer_adjusted): array {
    $facts_by_metric = [];
    foreach ($facts as $fact) {
      $metric = self::normalizeMetricName($fact->getMetricName());
      if ($metric !== NULL) {
        $facts_by_metric[$metric][] = $fact;
      }
    }

    $values = [];
    foreach ($facts_by_metric as $metric => $metric_facts) {
      $value = $this->getLocationTotal($metric_facts, $prefer_adjusted);
      if ($value !== NULL) {
        $values[$metric] = $value;
      }
    }
    return $values;
  }

  /**
   * Selects the applicable Fabric aggregation for one metric and location.
   */
  private function selectAggregationFacts(array $facts, bool $prefer_adjusted): array {
    if ($prefer_adjusted) {
      $adjusted_facts = array_filter($facts, fn (GhoFact $fact): bool => $fact->isAdjustedAggregation());
      if ($adjusted_facts) {
        return $adjusted_facts;
      }
    }
    return array_filter($facts, fn (GhoFact $fact): bool => $fact->isFullAggregation());
  }

  /**
   * Gets a total from location-neutral or non-overlapping location facts.
   *
   * Full-only selection and metrics without adjustments prefer the Full plan
   * total. Otherwise an Adjusted plan total wins, with per-location Adjusted
   * values and Full fallbacks summed when no Adjusted plan total exists.
   */
  private function getLocationTotal(array $facts, bool $prefer_adjusted): ?float {
    $facts_by_location = [];
    foreach ($facts as $fact) {
      $location_key = $fact->getLocationId() ?? 'plan_total';
      $facts_by_location[$location_key][] = $fact;
    }

    $plan_total_facts = $facts_by_location['plan_total'] ?? [];
    unset($facts_by_location['plan_total']);
    $has_adjusted_facts = $prefer_adjusted && array_filter($facts, fn (GhoFact $fact): bool => $fact->isAdjustedAggregation());
    // Location breakdowns can be partial even when a Full plan total exists.
    if ($plan_total_facts && !$has_adjusted_facts) {
      return $this->getCurrentFactValue($plan_total_facts, FALSE);
    }
    if ($prefer_adjusted && array_filter($plan_total_facts, fn (GhoFact $fact): bool => $fact->isAdjustedAggregation())) {
      return $this->getCurrentFactValue($plan_total_facts, TRUE);
    }
    if (empty($facts_by_location)) {
      return $plan_total_facts ? $this->getCurrentFactValue($plan_total_facts, $prefer_adjusted) : NULL;
    }

    $total = 0.0;
    foreach ($facts_by_location as $location_facts) {
      $value = $this->getCurrentFactValue($location_facts, $prefer_adjusted);
      if ($value === NULL) {
        return NULL;
      }
      $total += $value;
    }
    return $total;
  }

  /**
   * Gets the latest value for one metric and location.
   *
   * Conflicting values for the same location and date are ambiguous and cause
   * the metric to be omitted instead of silently double-counting the location.
   */
  private function getCurrentFactValue(array $facts, bool $prefer_adjusted): ?float {
    $facts = $this->selectAggregationFacts($facts, $prefer_adjusted);
    if (empty($facts)) {
      return NULL;
    }
    usort($facts, fn (GhoFact $a, GhoFact $b): int => strcmp($b->getAsOfDate() ?? '', $a->getAsOfDate() ?? ''));
    $latest_date = reset($facts)->getAsOfDate();
    $latest_facts = array_filter($facts, fn (GhoFact $fact): bool => $fact->getAsOfDate() === $latest_date);
    $values = array_values(array_unique(array_map(fn (GhoFact $fact): float => $fact->getValue(), $latest_facts)));
    return count($values) === 1 ? reset($values) : NULL;
  }

  /**
   * Maps Fabric machine names to stable application metric keys.
   *
   * Other normalized machine names are retained so future GHO metrics remain
   * available without extending this alias list first.
   */
  public static function normalizeMetricName(?string $metric): ?string {
    return match ($metric) {
      'population', 'total_population' => 'total_population',
      'in_need' => 'in_need',
      'target' => 'target',
      'expected_reach' => 'expected_reach',
      'reached', 'latest_reach', 'cumulative_reach' => 'latest_reach',
      'requirements', 'total_cost' => 'requirements',
      'funding' => 'funding',
      'prioritized_people_targeted' => 'prioritized_target',
      'prioritized_total_cost' => 'prioritized_requirements',
      default => $metric,
    };
  }

}
