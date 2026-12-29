<?php

namespace Drupal\ghi_blocks\Traits;

use Drupal\Core\Cache\Cache;
use Drupal\ghi_plans\PlanPublication;

/**
 * Trait for global plan overview blocks.
 */
trait GlobalPlanOverviewBlockTrait {

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    // Empty overviews must become visible after their year is published too.
    return Cache::mergeTags(parent::getCacheTags(), PlanPublication::CACHE_TAGS);
  }

  /**
   * Get the plan overview query.
   *
   * @return \Drupal\ghi_plans\Plugin\FabricQuery\PlanOverviewQuery
   *   The plan overview query plugin.
   */
  private function getPlanOverviewQuery() {
    /** @var \Drupal\ghi_plans\Plugin\FabricQuery\PlanOverviewQuery $query */
    $query = $this->getQueryHandler('plans_overview');
    return $query;
  }

}
