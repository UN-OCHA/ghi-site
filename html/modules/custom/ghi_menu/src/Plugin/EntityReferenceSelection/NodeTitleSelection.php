<?php

namespace Drupal\ghi_menu\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\Plugin\EntityReferenceSelection\NodeSelection;

/**
 * Matches each search word anywhere in a page title.
 */
#[EntityReferenceSelection(
  id: 'ghi_node_title:node',
  label: new TranslatableMarkup('Page title autocomplete'),
  entity_types: ['node'],
  group: 'ghi_node_title',
  weight: 0,
)]
class NodeTitleSelection extends NodeSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    if ($match === NULL || $match_operator !== 'CONTAINS') {
      return parent::buildEntityQuery($match, $match_operator);
    }

    // Keep core's access, bundle and sorting rules, then require every word
    // before applying the result limit. Country and year need not be adjacent.
    $query = parent::buildEntityQuery(NULL, $match_operator);
    foreach (preg_split('/\s+/u', trim($match), -1, PREG_SPLIT_NO_EMPTY) as $term) {
      $query->condition('title', $term, $match_operator);
    }
    return $query;
  }

}
