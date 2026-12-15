<?php

namespace Drupal\ghi_form_elements\Plugin\views\display;

use Drupal\views\Plugin\views\display\EntityReference;
use Drupal\views\Plugin\views\query\Sql;

/**
 * Requires every search word in the display's configured searchable fields.
 *
 * Replaces the core display class through hook_views_plugins_display_alter().
 */
class WordMatchEntityReference extends EntityReference {

  /**
   * {@inheritdoc}
   */
  public function query() {
    $options = $this->getOption('entity_reference_options') ?? [];
    $style = $this->getOption('style');
    $search_fields = array_filter($style['options']['search_fields'] ?? []);
    $terms = preg_split('/\s+/u', trim($options['match'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
    if (!$search_fields || !empty($this->view->live_preview) || !$this->view->query instanceof Sql || ($options['match_operator'] ?? 'CONTAINS') !== 'CONTAINS' || count($terms) < 2) {
      parent::query();
      return;
    }

    // Let core add the ID field and reference-validation restrictions without
    // treating the complete search string as one phrase.
    $this->setOption('entity_reference_options', ['match' => NULL] + $options);
    try {
      parent::query();
    }
    finally {
      $this->setOption('entity_reference_options', $options);
    }

    $query = $this->view->query;
    $columns = [];
    foreach ($search_fields as $field_id) {
      $handler = $this->view->field[$field_id];
      $table = $query->ensureTable($handler->table, $handler->relationship);
      $alias = $query->addField($table, $handler->realField);
      $field = $query->fields[$alias];
      $columns[] = $field['table'] . '.' . $field['field'];
    }

    $words = $this->connection->condition('AND');
    foreach (array_values(array_unique($terms)) as $index => $term) {
      $value = '%' . $this->connection->escapeLike($term) . '%';
      if ($this->getOption('group_by')) {
        // A grouped Plan can match different words on different country rows.
        // Test each word across the group before sorting and limiting results.
        $expressions = [];
        $arguments = [];
        foreach ($columns as $column_index => $column) {
          $placeholder = ':ghi_reference_word_' . $index . '_' . $column_index;
          $expressions[] = $column . ' LIKE ' . $placeholder;
          $arguments[$placeholder] = $value;
        }
        $query->addHavingExpression(0, 'MAX(CASE WHEN (' . implode(' OR ', $expressions) . ') THEN 1 ELSE 0 END) = 1', $arguments);
      }
      else {
        $fields = $this->connection->condition('OR');
        foreach ($columns as $column) {
          $fields->condition($column, $value, 'LIKE');
        }
        $words->condition($fields);
      }
    }
    if (!$this->getOption('group_by')) {
      $query->addWhere(0, $words);
    }
  }

}
