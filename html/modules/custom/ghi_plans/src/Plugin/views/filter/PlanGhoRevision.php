<?php

namespace Drupal\ghi_plans\Plugin\views\filter;

use Drupal\Core\Database\Query\Condition;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\InOperator;

/**
 * Filters the revision displayed for plans with GHO-backed metrics.
 */
#[ViewsFilter('plan_gho_revision')]
class PlanGhoRevision extends InOperator {

  /**
   * {@inheritdoc}
   */
  public function getValueOptions(): array {
    return $this->valueOptions ??= Plan::getGhoRevisionOptions();
  }

  /**
   * {@inheritdoc}
   */
  public function operators(): array {
    return ['in' => parent::operators()['in']];
  }

  /**
   * {@inheritdoc}
   */
  public function query(): void {
    if (empty($this->value)) {
      return;
    }
    $revision_table = $this->query->ensureTable('base_object__field_plan_gho_revision', $this->relationship);
    $source_table = $this->query->ensureTable('base_object__field_plan_data_source', $this->relationship);
    $prioritized_table = $this->query->ensureTable('base_object__field_plan_prioritized_source', $this->relationship);
    $revision_field = "$revision_table.field_plan_gho_revision_value";
    $revisions = (new Condition('OR'))->condition($revision_field, array_values($this->value), 'IN');
    if (in_array(Plan::GHO_REVISION_AUTO, $this->value, TRUE)) {
      // Match Plan::getGhoRevision(): missing or invalid settings display Auto,
      // including plans that predate the configurable revision field.
      $other_revisions = array_diff(array_keys(Plan::getGhoRevisionOptions()), [Plan::GHO_REVISION_AUTO]);
      $revisions->isNull($revision_field)->condition($revision_field, $other_revisions, 'NOT IN');
    }
    $sources = (new Condition('OR'))
      ->condition("$source_table.field_plan_data_source_value", Plan::DATA_SOURCE_GHO)
      ->condition("$prioritized_table.field_plan_prioritized_source_value", Plan::DATA_SOURCE_GHO);
    $this->query->addWhere($this->options['group'], $revisions);
    $this->query->addWhere($this->options['group'], $sources);
  }

}
