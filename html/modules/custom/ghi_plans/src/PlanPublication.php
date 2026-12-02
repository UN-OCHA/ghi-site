<?php

namespace Drupal\ghi_plans;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\ghi_gho\GhoPublication;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\ValueObject\PlanMetricValues;

/**
 * Applies the GHO embargo to complete plan entries, including mixed sources.
 */
class PlanPublication {

  /**
   * Invalidates public consumers even when the year did not previously exist.
   */
  public const CACHE_TAGS = ['gho_year_list'];

  /**
   * Constructs the plan publication policy.
   */
  public function __construct(private readonly ?GhoPublication $publication) {}

  /**
   * Whether either effective metric source requires a published GHO year.
   */
  public function usesGho(Plan $plan, ?string $source_override = NULL): bool {
    if ($source_override !== NULL) {
      return $source_override === Plan::DATA_SOURCE_GHO;
    }
    return $plan->getPlanDataSource() === Plan::DATA_SOURCE_GHO || $plan->getEffectivePrioritizedDataSource() === Plan::DATA_SOURCE_GHO;
  }

  /**
   * Checks publication without changing component-specific inclusion rules.
   */
  public function isAllowed(Plan $plan, ?string $source_override = NULL, ?CacheableMetadata $cacheability = NULL): bool {
    $cacheability?->addCacheableDependency($plan);
    $cacheability?->addCacheTags(self::CACHE_TAGS);
    // Existing sites must be able to bootstrap the update that installs
    // ghi_gho. Until then, a missing publication reader keeps GHO data hidden.
    return !$this->usesGho($plan, $source_override) || ($this->publication?->isPublished((int) $plan->getYear(), $cacheability) ?? FALSE);
  }

  /**
   * Explains country-trend eligibility after publication has been evaluated.
   */
  public function getCountryTrendExclusionReason(Plan $plan, PlanMetricValues $values): ?string {
    if ($plan->isRestricted()) {
      return 'restricted';
    }
    if ($plan->getPlanType() === NULL) {
      return 'missing_plan_type';
    }
    return !$plan->isReleased() && !$values->hasGhoSourceValues() ? 'unreleased' : NULL;
  }

}
