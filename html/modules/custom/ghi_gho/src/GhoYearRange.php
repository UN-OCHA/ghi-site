<?php

namespace Drupal\ghi_gho;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Determines the administration year range from existing homepage containers.
 */
class GhoYearRange {

  /**
   * Constructs the year range reader.
   */
  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Gets homepage years without depending on their publication state.
   *
   * @return int[]
   *   The existing homepage years in ascending order.
   */
  public function getHomepageYears(): array {
    if (!$this->entityTypeManager->hasDefinition('node')) {
      return [];
    }
    $years = [];
    foreach ($this->entityTypeManager->getStorage('node')->loadByProperties(['type' => 'homepage']) as $homepage) {
      $year = $homepage->hasField('field_year') ? (int) $homepage->get('field_year')->value : 0;
      if ($year) {
        $years[$year] = $year;
      }
    }
    sort($years);
    return $years;
  }

  /**
   * Gets the earliest usable year while allowing standalone module setup.
   */
  public function getMinimumYear(): int {
    return $this->getHomepageYears()[0] ?? 1900;
  }

}
