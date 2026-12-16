<?php

namespace Drupal\ghi_build_info;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_build_info\Definition\BuildInfoCatalog;

/**
 * Provides source-neutral metadata without importing Drupal entities.
 */
interface BuildInfoProviderInterface {

  /**
   * Returns the explicit provider identifier.
   */
  public function getId(): string;

  /**
   * Returns the provider's administration label.
   */
  public function label(): TranslatableMarkup;

  /**
   * Returns discoverable source identifiers and labels, if available.
   *
   * @return string[]
   *   Source labels keyed by source identifier.
   */
  public function getSources(): array;

  /**
   * Returns metadata for one explicitly identified source.
   *
   * @param string $source_id
   *   An ActivityInfo database ID or a legacy Fabric plan ID.
   *
   * @return \Drupal\ghi_build_info\Definition\BuildInfoCatalog|null
   *   The catalog, or NULL when the source is unavailable.
   */
  public function getCatalog(string $source_id): ?BuildInfoCatalog;

}
