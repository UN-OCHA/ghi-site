<?php

namespace Drupal\ghi_form_elements;

use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Entity\EntityAutocompleteMatcherInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ghi_form_elements\Helpers\TagifyIntegration;

/**
 * Adds presentation data after all existing search restrictions have run.
 */
final class AutocompleteMetadataMatcher implements EntityAutocompleteMatcherInterface {

  /**
   * Constructs the matcher.
   */
  public function __construct(private EntityAutocompleteMatcherInterface $inner, private EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * {@inheritdoc}
   */
  public function getMatches($target_type, $selection_handler, $selection_settings, $string = '') {
    $matches = $this->inner->getMatches($target_type, $selection_handler, $selection_settings, $string);
    if (!in_array($target_type, ['node', 'base_object', 'taxonomy_term'], TRUE)) {
      return $matches;
    }
    $ids = array_filter(array_map(fn ($match) => EntityAutocomplete::extractEntityIdFromAutocompleteInput($match['value']), $matches));
    $entities = $this->entityTypeManager->getStorage($target_type)->loadMultiple($ids);
    $accessible_matches = [];
    foreach ($matches as $match) {
      $id = EntityAutocomplete::extractEntityIdFromAutocompleteInput($match['value']);
      // Query access and entity label access can differ, e.g. orphaned imports.
      // Keep restricted placeholders for stored values, never new suggestions.
      if ($id && (!isset($entities[$id]) || !$entities[$id]->access('view label'))) {
        continue;
      }
      if (isset($entities[$id])) {
        // Retain the matcher's canonical value and HTML for native link fields.
        $match['tagify'] = TagifyIntegration::entityItem($entities[$id], count($selection_settings['target_bundles'] ?? []) !== 1);
      }
      $accessible_matches[] = $match;
    }
    return $accessible_matches;
  }

}
