<?php

namespace Drupal\ghi_plans;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\ValueObject\PlanMetricValues;

/**
 * Prepares plan data without changing any public publication decision.
 */
class GhoYearPreview {

  /**
   * Constructs the preview data provider.
   */
  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager, private readonly PlanMetricResolver $resolver, private readonly PlanPublication $publication) {}

  /**
   * Gets source inventory, configured values and aggregate-ready values.
   *
   * The resolver independently checks permission on every preview call.
   */
  public function getData(GhoYear $year): array {
    $entities = $this->entityTypeManager->getStorage('base_object')->loadByProperties([
      'type' => 'plan',
      'field_year' => $year->id(),
    ]);
    $plans = [];
    foreach ($entities as $plan) {
      if ($plan instanceof Plan) {
        $plans[$plan->getSourceId()] = $plan;
      }
    }
    uasort($plans, fn (Plan $a, Plan $b): int => strnatcasecmp($a->label(), $b->label()));
    // Publication rows and totals use the same Adjusted values as public
    // consumers. Keep the unfiltered source inventory on Full figures.
    $configured = $this->resolver->resolveForPreview($plans, for_aggregation: TRUE);
    return [
      'plans' => $plans,
      'gho' => $this->resolver->resolveForPreview($plans, Plan::DATA_SOURCE_GHO),
      'configured' => $configured,
      'aggregate' => $configured,
    ];
  }

  /**
   * Explains global eligibility with only this year's embargo lifted.
   *
   * Country trends deliberately do not use the global visibility flag.
   */
  public function getExclusionReasons(Plan $plan): array {
    $reasons = [];
    if (!$plan->get('field_visible_on_global_pages')->value) {
      $reasons[] = 'not_globally_visible';
    }
    return $reasons;
  }

  /**
   * Uses the same inclusion decision as public country-trend tables.
   */
  public function getCountryTrendExclusionReason(Plan $plan, PlanMetricValues $values): ?string {
    return $this->publication->getCountryTrendExclusionReason($plan, $values);
  }

}
