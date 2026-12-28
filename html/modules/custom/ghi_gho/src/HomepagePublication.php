<?php

namespace Drupal\ghi_gho;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Finds saved homepage containers and the frontpage's year-switchable block.
 */
class HomepagePublication {

  /**
   * Constructs the homepage publication reader.
   */
  public function __construct(private readonly EntityTypeManagerInterface $entityTypeManager, private readonly ConfigFactoryInterface $configFactory) {}

  /**
   * Gets homepage containers keyed by year, excluding ambiguous duplicates.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The containers, newest first.
   */
  public function getHomepages(): array {
    if (!$this->entityTypeManager->hasDefinition('node')) {
      return [];
    }
    $matches = [];
    foreach ($this->entityTypeManager->getStorage('node')->loadByProperties(['type' => 'homepage']) as $node) {
      if ($node instanceof NodeInterface && $node->hasField('field_year') && $year = (int) $node->get('field_year')->value) {
        $matches[$year][] = $node;
      }
    }
    $homepages = [];
    foreach ($matches as $year => $nodes) {
      if (count($nodes) === 1) {
        $homepages[$year] = reset($nodes);
      }
    }
    krsort($homepages);
    return $homepages;
  }

  /**
   * Finds one unambiguous saved Homepages block serving the frontpage.
   *
   * @return array|null
   *   The variant, component, default year and saved configuration fingerprint.
   */
  public function getDefaultBlock(?CacheableMetadata $cacheability = NULL): ?array {
    $site = $this->configFactory->get('system.site');
    $cacheability?->addCacheableDependency($site);
    // These integrations are optional: standalone GHO administration must
    // still work when Node or Page Manager is not installed.
    if (!$this->entityTypeManager->hasDefinition('page') || !$this->entityTypeManager->hasDefinition('page_variant')) {
      return NULL;
    }
    $cacheability?->addCacheTags($this->entityTypeManager->getDefinition('page')->getListCacheTags());
    $cacheability?->addCacheTags($this->entityTypeManager->getDefinition('page_variant')->getListCacheTags());
    $page = $this->entityTypeManager->getStorage('page')->load('homepage');
    if ($page) {
      $cacheability?->addCacheableDependency($page);
    }
    if (!$page || !$page->status() || $site->get('page.front') !== str_replace('/{year}', '', $page->getPath())) {
      return NULL;
    }
    $matches = [];
    foreach ($this->entityTypeManager->getStorage('page_variant')->loadByProperties(['page' => $page->id()]) as $variant) {
      $cacheability?->addCacheableDependency($variant);
      if ($variant->getVariantPluginId() !== 'layout_builder') {
        continue;
      }
      foreach ($variant->getVariantPlugin()->getSections() as $section) {
        foreach ($section->getComponents() as $component) {
          $configuration = $component->get('configuration');
          if ($component->getPluginId() === 'global_homepages' && ($configuration['visibility_status'] ?? NULL) !== 'hidden') {
            $matches[] = [
              'variant' => $variant,
              'component' => $component,
              // Match the block's default when the setting is absent. An
              // explicitly saved zero still means the latest published year.
              'year' => (int) ($configuration['hpc']['year'] ?? date('Y')),
              'fingerprint' => hash('sha256', serialize($variant->toArray())),
            ];
          }
        }
      }
    }
    return count($matches) === 1 ? reset($matches) : NULL;
  }

  /**
   * Gets the frontpage's configured year or newest published homepage fallback.
   *
   * This follows the public Homepages block, independently of GHO status and
   * without treating an explicitly requested historical page as the default.
   */
  public function getEffectiveYear(?CacheableMetadata $cacheability = NULL): ?int {
    $block = $this->getDefaultBlock($cacheability);
    if (!$block) {
      return NULL;
    }
    return $this->resolveDisplayedYear($block['year'], $this->getPublishedYears($cacheability));
  }

  /**
   * Applies the same fallback to saved and previewed homepage settings.
   *
   * @param int $default_year
   *   The configured year, or zero to use the latest published homepage.
   * @param int[] $published_years
   *   Published homepage years keyed by year.
   *
   * @return int|null
   *   The displayed year, or NULL if no homepage is published.
   */
  public function resolveDisplayedYear(int $default_year, array $published_years): ?int {
    return $published_years[$default_year] ?? ($published_years ? max($published_years) : NULL);
  }

  /**
   * Gets published homepage years for display and publication previews.
   *
   * @return int[]
   *   Published years keyed by year.
   */
  public function getPublishedYears(?CacheableMetadata $cacheability = NULL): array {
    if (!$this->entityTypeManager->hasDefinition('node')) {
      return [];
    }
    // Include the list tag even when no container is published, so publishing
    // the first container invalidates an empty cached Operations menu.
    $cacheability?->addCacheTags(['node_list:homepage']);
    $years = [];
    $homepages = $this->entityTypeManager->getStorage('node')->loadByProperties([
      'type' => 'homepage',
      'status' => NodeInterface::PUBLISHED,
    ]);
    foreach ($homepages as $homepage) {
      $cacheability?->addCacheableDependency($homepage);
      if ($homepage->hasField('field_year') && $year = (int) $homepage->get('field_year')->value) {
        $years[$year] = $year;
      }
    }
    return $years;
  }

}
