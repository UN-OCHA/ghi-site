<?php

namespace Drupal\ghi_templates\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\Plugin\EntityReferenceSelection\NodeSelection;

/**
 * Finds template sources by page title, operation and plan year.
 */
#[EntityReferenceSelection(
  id: 'ghi_template_source:node',
  label: new TranslatableMarkup('Page template source'),
  entity_types: ['node'],
  group: 'ghi_template_source',
  weight: 0,
)]
class TemplateSourceSelection extends NodeSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    // Keep core's bundle and access conditions without its title-only search.
    $query = parent::buildEntityQuery(NULL, $match_operator);
    if ($match === NULL || trim($match) === '') {
      return $query;
    }

    // Overview references its plan directly; subpages reference their section.
    $plan_paths = [
      'field_base_object.entity:base_object.',
      'field_entity_reference.entity:node.field_base_object.entity:base_object.',
    ];
    foreach (preg_split('/\s+/u', trim($match), -1, PREG_SPLIT_NO_EMPTY) as $term) {
      $condition = $query->orConditionGroup()
        ->condition('title', $term, $match_operator)
        ->condition('field_entity_reference.entity:node.title', $term, $match_operator);
      foreach ($plan_paths as $path) {
        $condition->condition($path . 'name', $term, $match_operator);
        if (preg_match('/^[0-9]{4}$/', $term)) {
          $condition->condition($path . 'field_year', (int) $term);
        }
      }
      // Every word must match, but it can match a different related field.
      $query->condition($condition);
    }
    return $query;
  }

}
