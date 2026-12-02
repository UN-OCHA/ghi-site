<?php

namespace Drupal\ghi_gho;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads publication decisions independently of plans and homepage containers.
 */
class GhoPublication {

  /**
   * Constructs the publication reader.
   */
  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Checks a year, retaining dependencies even when no record exists yet.
   */
  public function isPublished(int $year, ?CacheableMetadata $cacheability = NULL): bool {
    $cacheability?->addCacheTags(['gho_year_list']);
    $entity = $this->entityTypeManager->getStorage('gho_year')->load($year);
    if ($entity) {
      $cacheability?->addCacheableDependency($entity);
    }
    // Imported data never constitutes permission to publish a missing year.
    return $entity?->isPublished() ?? FALSE;
  }

}
