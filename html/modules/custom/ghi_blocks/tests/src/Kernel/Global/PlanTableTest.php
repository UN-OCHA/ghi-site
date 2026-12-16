<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Global;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\ghi_blocks\Plugin\Block\GlobalPage\PlanTable;
use Drupal\Tests\ghi_blocks\Kernel\PlanBlockKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests the Plan Table block plugin.
 */
#[Group('ghi_blocks')]
class PlanTableTest extends PlanBlockKernelTestBase {

  use ProphecyTrait;

  /**
   * Tests the block plugin instantiation.
   */
  public function testBlockPluginInstantiation() {
    $plugin = $this->getBlockPlugin();
    $this->assertInstanceOf(PlanTable::class, $plugin);
  }

  /**
   * Tests block plugin annotation and metadata.
   */
  public function testBlockPluginAnnotation() {
    $plugin = $this->getBlockPlugin();
    $definition = $plugin->getPluginDefinition();

    $this->assertEquals('global_plan_table', $definition['id']);
    $this->assertEquals('Plan table', (string) $definition['admin_label']);
    $this->assertEquals('Global', (string) $definition['category']);

    $metadata = $plugin->metadata();
    $this->assertIsArray($metadata->dataSources);

    $data_sources = $metadata->dataSources;
    $this->assertArrayHasKey('plans_overview', $data_sources);
  }

  /**
   * Tests the default block configuration.
   */
  public function testDefaultConfiguration() {
    $plugin = $this->getBlockPlugin();
    $default_config = $this->callPrivateMethod($plugin, 'getConfigurationDefaults');

    $this->assertArrayHasKey('plans', $default_config);
    $this->assertArrayHasKey('hide_unpublished', $default_config['plans']);
    $this->assertFalse($default_config['plans']['hide_unpublished']);
    $this->assertArrayHasKey('hide_empty_requirements', $default_config['plans']);
    $this->assertFalse($default_config['plans']['hide_empty_requirements']);
    $this->assertArrayHasKey('table', $default_config);
    $this->assertArrayHasKey('top_note', $default_config['table']);
    $this->assertArrayHasKey('fts_icon', $default_config['table']);
    $this->assertTrue($default_config['table']['fts_icon']);
  }

  /**
   * Tests the block build with empty plans.
   */
  public function testBlockBuildWithEmptyPlans() {
    $plugin = $this->getBlockPlugin();
    $this->mockEmptyPlanOverviewQuery($plugin);

    $build = $plugin->buildContent();

    $this->assertNull($build);
  }

  /**
   * Tests the block build returns an array structure.
   */
  public function testBlockBuildReturnsArray() {
    $plugin = $this->getBlockPlugin();

    $plans = [
      $this->mockPlan()->reveal(),
    ];
    $this->mockPlanOverviewQuery($plugin, $plans);

    $build = $plugin->buildContent();

    $this->assertIsArray($build);
    $this->assertArrayHasKey('#cache', $build);
  }

  /**
   * Tests the global numeric style is a render-cache dependency.
   */
  public function testBlockBuildIncludesNumericDisplayStyleCacheTag(): void {
    $plugin = $this->getBlockPlugin();
    $this->mockPlanOverviewQuery($plugin, [$this->mockPlan()->reveal()]);

    $build = $plugin->doBuildContent([
      '#attributes' => [],
      '#theme_wrappers' => [
        'container' => [
          '#attributes' => [],
        ],
      ],
    ]);

    $this->assertContains('config:hpc_common.settings', $build['#cache']['tags']);
    $this->assertTrue($build[0]['#distributed_columns']);
  }

  /**
   * Tests the buildTableData method with empty plans.
   */
  public function testBuildTableDataWithEmptyPlans() {
    $plugin = $this->getBlockPlugin();
    $this->mockEmptyPlanOverviewQuery($plugin);

    $table_data = $plugin->buildTableData();

    $this->assertNull($table_data);
  }

  /**
   * Tests the buildTableData method returns an array structure with plans.
   */
  public function testBuildTableDataReturnsArray() {
    $plugin = $this->getBlockPlugin();

    $plans = [
      $this->mockPlan()->reveal(),
    ];
    $this->mockPlanOverviewQuery($plugin, $plans);

    $table_data = $plugin->buildTableData();

    $this->assertIsArray($table_data);
    $this->assertArrayHasKey('header', $table_data);
    $this->assertArrayHasKey('rows', $table_data);
    $this->assertArrayHasKey('cache_tags', $table_data);
    $row = reset($table_data['rows']);
    $this->assertTrue($row['inneed']['data'][0]['#table_cell']);
  }

  /**
   * Tests plan footnotes are included in table cells and Excel exports.
   */
  public function testPlanFootnotes(): void {
    $this->config('ghi_blocks.global_settings')->set('2024', [
      'requirements' => TRUE,
      'prioritized_target' => TRUE,
      'prioritized_requirements' => TRUE,
    ])->save();
    $notes = [
      'in_need' => 'People in need footnote',
      'target' => 'Target footnote',
      'prioritized_target' => 'Prioritized target footnote',
      'requirements' => 'Requirements footnote',
      'prioritized_requirements' => 'Prioritized requirements footnote',
    ];
    $plan = $this->mockPlan([
      'prioritized_target' => 0,
      'prioritized_requirements' => 0,
      'footnotes' => $notes,
    ])->reveal();
    $unannotated_plan = $this->mockPlan([
      'prioritized_target' => 100,
      'prioritized_requirements' => 1000,
      'footnotes' => ['target' => 'Another target footnote', 'requirements' => 'Another requirements footnote'],
    ])->reveal();
    $plugin = $this->getBlockPlugin();
    $this->mockPlanOverviewQuery($plugin, [$plan, $unannotated_plan]);

    $columns = [
      'inneed' => 'in_need',
      'targeted' => 'target',
      'prioritized_target' => 'prioritized_target',
      'requirements' => 'requirements',
      'prioritized_requirements' => 'prioritized_requirements',
    ];
    foreach ([$plugin->buildTableData(), $plugin->buildDownloadData()] as $table) {
      $row = $table['rows'][$plan->id()];
      foreach ($columns as $column => $property) {
        $this->assertSame($notes[$property], $row[$column]['data'][1]['#tooltip']['#plain_text']);
        $this->assertSame($notes[$property], $row[$column]['export_commentary']);
        $this->assertTrue($row[$column]['data'][0]['#table_cell']);
      }
      foreach (['prioritized_target', 'prioritized_requirements'] as $property) {
        $this->assertSame(0, $row[$property]['data-raw-value']);
        $this->assertNull($table['rows'][$unannotated_plan->id()][$property]['data'][1]);
        $this->assertNull($table['rows'][$unannotated_plan->id()][$property]['export_commentary']);
      }
    }
  }

  /**
   * Tests missing metric values remain distinct from actual zeroes.
   */
  public function testMissingValuesRemainDistinctFromZeroes(): void {
    $year_config = array_fill_keys([
      'funding',
      'requirements',
      'prioritized_target',
      'prioritized_requirements',
      'coverage',
      'caseload_expected_reach',
      'caseload_expected_reached',
      'caseload_latest_reach',
      'caseload_reached',
    ], TRUE);
    $this->config('ghi_blocks.global_settings')->set('2024', $year_config)->save();

    $missing_plan = $this->mockPlan([
      'in_need' => NULL,
      'target' => NULL,
      'prioritized_target' => NULL,
      'latest_reach' => NULL,
      'expected_reach' => NULL,
      'requirements' => NULL,
      'prioritized_requirements' => NULL,
      'funding' => NULL,
      'coverage' => NULL,
      'can_link_to_fts' => TRUE,
    ])->reveal();
    $zero_plan = $this->mockPlan([
      'in_need' => 0,
      'target' => 0,
      'prioritized_target' => 0,
      'latest_reach' => 0,
      'expected_reach' => 0,
      'requirements' => 0,
      'prioritized_requirements' => 0,
      'funding' => 0,
      'coverage' => 0,
      'can_link_to_fts' => TRUE,
    ])->reveal();
    $plugin = $this->getBlockPlugin();
    $this->mockPlanOverviewQuery($plugin, [$missing_plan, $zero_plan]);

    $rows = $plugin->buildTableData()['rows'];
    $missing_metrics = [
      'prioritized_target' => '#amount',
      'expected_reach' => '#amount',
      'expected_reached' => '#percent',
      'requirements' => '#value',
      'prioritized_requirements' => '#value',
      'funding' => '#value',
      'coverage' => '#percent',
    ];
    foreach ($missing_metrics as $key => $theme_value_key) {
      $this->assertSame('', $rows[$missing_plan->id()][$key]['data-raw-value']);
      $this->assertEquals(0, $rows[$zero_plan->id()][$key]['data-raw-value']);
      $data = $rows[$missing_plan->id()][$key]['data'];
      $render = isset($data['#theme']) ? $data : $data[0];
      $this->assertSame('-', $render[$theme_value_key]);
    }
    $this->assertSame('Pending', (string) $rows[$missing_plan->id()]['reached']['data']['#percent']);
    $this->assertSame('Pending', (string) $rows[$missing_plan->id()]['latest_reach']['data']['#amount']);
    $this->assertSame('-', $rows[$missing_plan->id()]['inneed']['data'][0]['#amount']);
    $this->assertSame('-', $rows[$missing_plan->id()]['targeted']['data'][0]['#amount']);

    foreach (['inneed', 'targeted', 'latest_reach', 'reached'] as $key) {
      $this->assertSame('', $rows[$missing_plan->id()][$key]['data-raw-value']);
      $this->assertEquals(0, $rows[$zero_plan->id()][$key]['data-raw-value']);
    }
    $this->assertSame('hpc_currency', $rows[$missing_plan->id()]['requirements']['data'][0]['#theme']);
    $this->assertSame('link', $rows[$zero_plan->id()]['requirements']['data'][0]['#type']);
    $this->assertSame('hpc_currency', $rows[$zero_plan->id()]['requirements']['data'][0]['#title']['#theme']);
    $this->assertSame('hpc_percent', $rows[$missing_plan->id()]['coverage']['data']['#theme']);
    $this->assertSame('link', $rows[$zero_plan->id()]['coverage']['data']['#type']);
    $this->assertSame('hpc_percent', $rows[$zero_plan->id()]['coverage']['data']['#title']['#theme']);
  }

  /**
   * Tests the buildDownloadData method returns an array.
   */
  public function testBuildDownloadDataReturnsArray() {
    $plugin = $this->getBlockPlugin();

    $plans = [
      $this->mockPlan()->reveal(),
    ];
    $this->mockPlanOverviewQuery($plugin, $plans);

    $download_data = $plugin->buildDownloadData();

    $this->assertIsArray($download_data);
    $this->assertArrayHasKey('header', $download_data);
    $this->assertArrayHasKey('rows', $download_data);
  }

  /**
   * Tests block contexts requirements.
   */
  public function testBlockContexts() {
    $plugin = $this->getBlockPlugin();
    $definition = $plugin->getPluginDefinition();

    $this->assertArrayHasKey('context_definitions', $definition);
    $this->assertArrayHasKey('node', $definition['context_definitions']);
    $this->assertArrayHasKey('year', $definition['context_definitions']);
  }

  /**
   * Tests cache tags generation.
   */
  public function testCacheTags() {
    $plugin = $this->getBlockPlugin();
    $configuration = $plugin->getConfiguration();
    $configuration['uuid'] = 'block_uuid';
    $plugin->setConfiguration($configuration);

    $plans = [
      $this->mockPlan()->reveal(),
    ];
    $this->mockPlanOverviewQuery($plugin, $plans);

    $cache_tags = $plugin->getCacheTags();
    $this->assertIsArray($cache_tags);
    $this->assertContains('global_plan_table:block_uuid', $cache_tags);

    $build = $plugin->buildContent();
    $this->assertContains('plan-overview:test', $build['#cache']['tags']);
  }

  /**
   * Get a block plugin with default configuration.
   *
   * @param array $additional_config
   *   Additional configuration to merge with defaults.
   *
   * @return \Drupal\ghi_blocks\Plugin\Block\GlobalPage\PlanTable
   *   The block plugin instance.
   */
  private function getBlockPlugin(array $additional_config = []) {
    $configuration = array_merge([
      'plans' => [
        'hide_unpublished' => FALSE,
        'hide_empty_requirements' => FALSE,
      ],
      'table' => [
        'top_note' => NULL,
        'fts_icon' => TRUE,
        'comment' => NULL,
      ],
    ], $additional_config);

    $contexts = [
      'year' => new Context(new ContextDefinition('integer'), 2024),
    ];

    return $this->createBlockPlugin('global_plan_table', $configuration, $contexts);
  }

  /**
   * Creates a mock plan for testing purposes.
   *
   * @return \Prophecy\Prophecy\ObjectProphecy
   *   The mocked plan object.
   */
  private function mockPlan(array $values = []) {
    static $id = 0;
    $id++;

    $values += [
      'in_need' => 100000,
      'target' => 80000,
      'prioritized_target' => NULL,
      'latest_reach' => 60000,
      'expected_reach' => 70000,
      'requirements' => 2000000,
      'prioritized_requirements' => NULL,
      'funding' => 1000000,
      'coverage' => 50.0,
      'can_link_to_fts' => FALSE,
      'footnotes' => [],
    ];

    $plan_name = 'Test Plan ' . $id;

    $plan_entity = $this->prophesize('\Drupal\ghi_plans\Entity\Plan');
    $plan_entity->id()->willReturn($id);
    $plan_entity->getShortName()->willReturn($plan_name);
    $plan_entity->getYear()->willReturn(2024);
    $plan_entity->getCacheTags()->willReturn(['plan:' . $id]);
    $plan_entity->hasField('field_footnotes')->willReturn(!empty($values['footnotes']));
    if ($values['footnotes']) {
      $plan_entity->get('field_footnotes')->willReturn($this->mockFootnotes($values['footnotes']));
    }
    $plan_entity->needsYear()->willReturn(FALSE);
    $plan_entity->canLinkToFts()->willReturn($values['can_link_to_fts']);
    $plan_entity->getSourceId()->willReturn($id);
    $plan_entity->label()->willReturn($plan_name);
    $plan_entity->toUrl(Argument::any())->willReturn(NULL);
    $plan_entity->getPlanStatusLabel()->willReturn('Published');

    $plan_type = $this->prophesize('\Drupal\ghi_plans\Entity\PlanType');
    $plan_type->id()->willReturn('hrp');
    $plan_type->label()->willReturn('Humanitarian Response Plan');
    $plan_type->getAbbreviation()->willReturn('HRP');

    $plan = $this->prophesize('\Drupal\ghi_plans\ApiObjects\Partials\PlanOverviewPlan');
    $plan->id()->willReturn($id);
    $plan->getName()->willReturn($plan_name);
    $plan->getEntity()->willReturn($plan_entity->reveal());
    $plan->getRequirements()->willReturn($values['requirements']);
    $plan->getFunding()->willReturn($values['funding']);
    $plan->getCoverage(2)->willReturn($values['coverage']);
    $plan->getCaseloadValue('in_need')->willReturn($values['in_need']);
    $plan->getCaseloadValue('target')->willReturn($values['target']);
    $plan->getPrioritizedTarget()->willReturn($values['prioritized_target']);
    $plan->getPrioritizedRequirements()->willReturn($values['prioritized_requirements']);
    $plan->getCaseloadValue('latest_reach')->willReturn($values['latest_reach']);
    $plan->getCaseloadValue('expected_reach', 'Expected Reach')->willReturn($values['expected_reach']);
    $plan->getPlanType()->willReturn($plan_type->reveal());
    $plan->getTypeShortName()->willReturn('HRP');
    $plan->isPartOfGho()->willReturn(FALSE);
    $plan->getPlanDocumentUri()->willReturn(NULL);
    $plan->getPlanStatus()->willReturn(TRUE);
    $plan->getPlanStatusLabel()->willReturn('Published');

    return $plan;
  }

  /**
   * Mocks a footnotes field with the given texts keyed by property.
   */
  private function mockFootnotes(array $notes): FieldItemListInterface {
    $definition = $this->createMock(FieldDefinitionInterface::class);
    $definition->method('getSetting')->with('available_properties')->willReturn(array_keys($notes));
    $values = [];
    foreach ($notes as $property => $text) {
      $values[] = ['property' => $property, 'footnote' => $text];
    }
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn(FALSE);
    $field->method('getFieldDefinition')->willReturn($definition);
    $field->method('getValue')->willReturn($values);
    return $field;
  }

  /**
   * Mocks the plan overview query for the plugin.
   *
   * @param \Drupal\ghi_blocks\Plugin\Block\GlobalPage\PlanTable $plugin
   *   The PlanTable plugin instance.
   * @param array $plans
   *   An array of mocked plans.
   */
  private function mockPlanOverviewQuery(PlanTable $plugin, array $plans) {
    $plan_ids = array_map(function ($plan) {
      return $plan->id();
    }, $plans);

    $plans_query = $this->prophesize('\Drupal\ghi_plans\Plugin\FabricQuery\PlanOverviewQuery');
    $plans_query->getPlans()->willReturn(array_combine($plan_ids, $plans));
    $plans_query->getCacheTags()->willReturn(['plan-overview:test']);

    $reflection = new \ReflectionClass($plugin);
    $property = $reflection->getProperty('queryHandlers');
    $property->setValue($plugin, [
      'plans_overview' => $plans_query->reveal(),
    ]);
  }

  /**
   * Mocks the empty plan overview query for the plugin.
   *
   * @param \Drupal\ghi_blocks\Plugin\Block\GlobalPage\PlanTable $plugin
   *   The PlanTable plugin instance.
   */
  private function mockEmptyPlanOverviewQuery(PlanTable $plugin) {
    $plans_query = $this->prophesize('\Drupal\ghi_plans\Plugin\FabricQuery\PlanOverviewQuery');
    $plans_query->getPlans()->willReturn([]);

    $reflection = new \ReflectionClass($plugin);
    $property = $reflection->getProperty('queryHandlers');
    $property->setValue($plugin, [
      'plans_overview' => $plans_query->reveal(),
    ]);
  }

}
