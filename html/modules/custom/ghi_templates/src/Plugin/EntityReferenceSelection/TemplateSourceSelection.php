<?php

namespace Drupal\ghi_templates\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_templates\Entity\PageTemplateInterface;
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
    if (isset($this->entityFieldManager->getFieldStorageDefinitions('node')['field_orphaned'])) {
      // Orphaned imports remain viewable but cannot supply a usable source.
      // Filter before LIMIT, including ID validation, rather than hiding them
      // only after they have displaced valid suggestions.
      $usable = $query->orConditionGroup()
        ->notExists('field_orphaned')
        ->condition('field_orphaned', 0);
      $template = $this->getConfiguration()['entity'] ?? NULL;
      if ($match === NULL && $template instanceof PageTemplateInterface && !$template->isNew()) {
        // An immutable saved origin may become orphaned later. Keep that
        // existing reference valid when editing the template's other fields.
        $saved = $this->entityTypeManager->getStorage('page_template')->loadUnchanged($template->id());
        $source_id = $saved?->get('field_entity_reference')->target_id;
        if ($source_id) {
          $usable->condition('nid', $source_id);
        }
      }
      $query->condition($usable);
    }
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
