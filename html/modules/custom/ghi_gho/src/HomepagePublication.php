<?php

namespace Drupal\ghi_gho;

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
  public function getDefaultBlock(): ?array {
    // These integrations are optional: standalone GHO administration must
    // still work when Node or Page Manager is not installed.
    if (!$this->entityTypeManager->hasDefinition('page') || !$this->entityTypeManager->hasDefinition('page_variant')) {
      return NULL;
    }
    $page = $this->entityTypeManager->getStorage('page')->load('homepage');
    if (!$page || !$page->status() || $this->configFactory->get('system.site')->get('page.front') !== str_replace('/{year}', '', $page->getPath())) {
      return NULL;
    }
    $matches = [];
    foreach ($this->entityTypeManager->getStorage('page_variant')->loadByProperties(['page' => $page->id()]) as $variant) {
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

}
