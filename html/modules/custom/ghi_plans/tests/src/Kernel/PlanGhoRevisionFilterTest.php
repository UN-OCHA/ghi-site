<?php

namespace Drupal\Tests\ghi_plans\Kernel;

use Drupal\Tests\ghi_base_objects\Kernel\BaseObjectKernelTestBase;
use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests filtering the revisions actually displayed in the plan listing.
 */
#[Group('ghi_plans')]
class PlanGhoRevisionFilterTest extends BaseObjectKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['options', 'views', 'ghi_plans'];

  /**
   * Tests defaults, explicit choices, mixed sources and the unfiltered listing.
   */
  public function testRevisionFilter(): void {
    $this->createBaseObjectType([
      'id' => 'plan',
      'field_plan_data_source' => ['type' => 'list_string', 'label' => 'Plan metric source'],
      'field_plan_prioritized_source' => ['type' => 'list_string', 'label' => 'Prioritized metric source'],
      'field_plan_gho_revision' => ['type' => 'list_string', 'label' => 'GHO data revision'],
    ]);
    $cases = [
      'legacy GHO' => ['gho', NULL, NULL],
      'empty stored revision' => ['gho', NULL, ''],
      'legacy prioritized override' => ['plan', 'gho', NULL],
      'invalid legacy revision' => ['gho', NULL, 'unsupported'],
      'GHO Original' => ['gho', NULL, 'GHO'],
      'GHO with Country Module prioritized' => ['gho', 'plan', 'GHO'],
      'Plan Original' => ['gho', NULL, 'PLO'],
      'Plan Revised prioritized override' => ['plan', 'gho', 'PLR'],
      'GHO Revised' => ['gho', NULL, 'GHU'],
      'Auto' => ['gho', NULL, 'auto'],
      'Country Module with inactive PLO setting' => ['plan', NULL, 'PLO'],
      'Country Module default' => ['plan', NULL, NULL],
    ];
    $ids = [];
    foreach ($cases as $name => [$source, $prioritized, $revision]) {
      $ids[$name] = $this->createBaseObject([
        'type' => 'plan',
        'field_plan_data_source' => $source,
        'field_plan_prioritized_source' => $prioritized,
        'field_plan_gho_revision' => $revision,
      ])->id();
    }
    $expected = [
      'GHO' => [
        $ids['GHO Original'],
        $ids['GHO with Country Module prioritized'],
      ],
      'PLO' => [$ids['Plan Original']],
      'PLR' => [$ids['Plan Revised prioritized override']],
      'GHU' => [$ids['GHO Revised']],
      'auto' => [
        $ids['Auto'],
        $ids['legacy GHO'],
        $ids['empty stored revision'],
        $ids['legacy prioritized override'],
        $ids['invalid legacy revision'],
      ],
    ];
    foreach ($expected as $revision => $expected_ids) {
      $view = $this->createView([$revision]);
      $view->execute();
      $actual = array_map(fn ($row) => $view->field['id']->getValue($row), $view->result);
      $this->assertEqualsCanonicalizing($expected_ids, $actual, $revision);
      $this->assertSame(['auto', 'GHO', 'GHU', 'PLO', 'PLR'], array_keys($view->filter['revision']->getValueOptions()));
    }
    $view = $this->createView([]);
    $view->execute();
    $this->assertCount(count($cases), $view->result);
  }

  /**
   * Creates a minimal real View that exercises the SQL filter plugin.
   */
  private function createView(array $revisions): ViewExecutable {
    return View::create([
      'id' => 'plan_revision_filter_test',
      'base_table' => 'base_object',
      'base_field' => 'id',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => [
            'access' => ['type' => 'none'],
            'pager' => ['type' => 'none'],
            'cache' => ['type' => 'none'],
            'fields' => [
              'id' => [
                'id' => 'id',
                'table' => 'base_object',
                'field' => 'id',
                'plugin_id' => 'field',
                'entity_type' => 'base_object',
                'entity_field' => 'id',
              ],
            ],
            'filters' => [
              'revision' => [
                'id' => 'plan_gho_revision',
                'table' => 'base_object',
                'field' => 'plan_gho_revision',
                'plugin_id' => 'plan_gho_revision',
                'operator' => 'in',
                'value' => $revisions,
                'group' => 1,
              ],
            ],
          ],
        ],
      ],
    ])->getExecutable();
  }

}
