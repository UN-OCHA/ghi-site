<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Plan;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ghi_blocks\Interfaces\ConfigurableTableBlockInterface;
use Drupal\ghi_blocks\Interfaces\ConfigValidationInterface;
use Drupal\ghi_blocks\Interfaces\MultiStepFormBlockInterface;
use Drupal\ghi_blocks\Plugin\Block\Plan\PlanHeadlineFigures;
use Drupal\ghi_plans\ApiObjects\Attachments\Attachment;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\PlanMetricResolver;
use Drupal\ghi_plans\Plugin\EndpointQuery\FlowSearchQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentPrototypeQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\GoverningEntityQuery;
use Drupal\ghi_plans\ValueObject\PlanMetricValues;
use Drupal\hpc_api\Query\EndpointQueryManager;
use Drupal\hpc_api\Query\FabricQueryManager;
use Drupal\Tests\ghi_blocks\Kernel\PlanBlockKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;

/**
 * Tests the plan headline figures block plugin.
 */
#[Group('ghi_blocks')]
class PlanHeadlineFiguresTest extends PlanBlockKernelTestBase {

  /**
   * Tests the block properties.
   */
  public function testBlockProperties() {
    $plugin = $this->getBlockPlugin(FALSE);
    $this->assertInstanceOf(PlanHeadlineFigures::class, $plugin);
    $this->assertInstanceOf(MultiStepFormBlockInterface::class, $plugin);
    $this->assertInstanceOf(ConfigurableTableBlockInterface::class, $plugin);
    $this->assertInstanceOf(ConfigValidationInterface::class, $plugin);

    $allowed_item_types = $plugin->getAllowedItemTypes();
    $this->assertCount(8, $allowed_item_types);
    $this->assertArrayHasKey('item_group', $allowed_item_types);
    $this->assertArrayHasKey('line_break', $allowed_item_types);
    $this->assertArrayHasKey('funding_data', $allowed_item_types);
    $this->assertArrayHasKey('entity_counter', $allowed_item_types);
    $this->assertArrayHasKey('project_counter', $allowed_item_types);
    $this->assertArrayHasKey('attachment_data', $allowed_item_types);
    $this->assertArrayHasKey('plan_metric_data', $allowed_item_types);
    $this->assertArrayHasKey('label_value', $allowed_item_types);

    $this->assertSame('Headline Figures', $plugin->label());

    $config_forms = $plugin->metadata()->configForms;
    $this->assertIsArray($config_forms);
    $this->assertCount(2, $config_forms);
    $this->assertArrayHasKey($plugin->getDefaultSubform(), $config_forms);
    $this->assertEquals('key_figures', $plugin->getDefaultSubform());
  }

  /**
   * Tests the buildContent method.
   */
  public function testBuildContent() {
    $plugin = $this->getBlockPlugin(FALSE);
    $build = $plugin->buildContent();
    $this->assertNull($build);

    $plugin = $this->getBlockPlugin();
    $build = $plugin->buildContent();
    $this->assertIsArray($build);
    $this->assertArrayHasKey(0, $build);
    $this->assertEquals('tab_container', $build[0]['#theme']);
    $this->assertEquals('Population', $build[0]['#tabs'][0]['title']['#markup']);
    $this->assertCount(1, $build[0]['#tabs'][0]['items']['#items']);
    $item = $build[0]['#tabs'][0]['items']['#items'][0];
    $this->assertEquals('label_value', $item['#wrapper_attributes']['data-item-type']);
    $this->assertEquals(100, $item['#wrapper_attributes']['data-raw-value']);
  }

  /**
   * Tests source-aware plan metrics in headline figures.
   */
  public function testPlanMetricData(): void {
    $this->setPlanMetricValues(['in_need' => 125000]);

    $plugin = $this->getBlockPlugin([
      'key_figures' => [
        'items' => [
          [
            'id' => 0,
            'item_type' => 'item_group',
            'config' => ['label' => 'Population'],
          ],
          [
            'id' => 1,
            'item_type' => 'plan_metric_data',
            'config' => ['metric' => 'in_need'],
            'pid' => 0,
          ],
        ],
      ],
    ]);
    $build = $plugin->buildContent();
    $item = $build[0]['#tabs'][0]['items']['#items'][0];
    $this->assertEquals('People in need', $item['#title']);
    $this->assertEquals(125000, $item[0]['#amount']);
    $this->assertEquals('gho', $item['#wrapper_attributes']['data-plan-data-source']);
    $this->assertContains('plan_id:' . $plugin->getContextValue('plan')->getSourceId(), $item[0]['#cache']['tags']);
  }

  /**
   * Tests missing, zero and rounded values in prioritized headline figures.
   */
  public function testPrioritizedMetricDisplay(): void {
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $plugin = $this->getBlockPlugin();
    $renderer = $this->container->get('renderer');
    $cases = [
      ['prioritized_target', 0, 'auto', '0'],
      ['prioritized_requirements', 0, 'auto', '$0'],
      ['prioritized_target', 1260000, 'auto', '1.3m'],
      ['prioritized_requirements', 1260000, 'auto', '$1.3m'],
      ['prioritized_target', NULL, 'auto', 'No data'],
      ['prioritized_requirements', NULL, 'auto', 'No data'],
      ['prioritized_target', NULL, 'raw', 'No data'],
    ];
    foreach ($cases as [$metric, $value, $formatting, $expected]) {
      $this->setPlanMetricValues([$metric => $value]);
      $item = $plugin->getItemTypePluginForColumn([
        'item_type' => 'plan_metric_data',
        'config' => ['metric' => $metric, 'formatting' => $formatting],
      ]);
      $build = $item->getRenderArray();
      $this->assertSame($value, $item->getValue());
      $this->assertContains('plan_id:' . $plugin->getContextValue('plan')->getSourceId(), $build['#cache']['tags']);
      $this->assertSame($expected, trim(strip_tags((string) $renderer->renderInIsolation($build))), "$metric ($formatting)");
    }
  }

  /**
   * Tests footnotes render with formatted and raw metrics from either source.
   */
  public function testPlanMetricFootnotes(): void {
    $this->installPlanFootnotesField();
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $plugin = $this->getBlockPlugin();
    $plan = $plugin->getContextValue('plan');
    $footnotes = [
      ['property' => 'in_need', 'footnote' => 'PiN <note> & context'],
      ['property' => 'target', 'footnote' => 'Target footnote'],
      ['property' => 'prioritized_target', 'footnote' => 'Prioritized target footnote'],
      ['property' => 'estimated_reach', 'footnote' => 'Expected reach footnote'],
      ['property' => 'requirements', 'footnote' => 'Requirements footnote'],
      ['property' => 'prioritized_requirements', 'footnote' => 'Prioritized requirements footnote'],
      ['property' => 'funding', 'footnote' => 'Funding footnote'],
    ];
    $metrics = [
      'in_need' => 'PiN <note> & context',
      'target' => 'Target footnote',
      'prioritized_target' => 'Prioritized target footnote',
      'expected_reach' => 'Expected reach footnote',
      'requirements' => 'Requirements footnote',
      'prioritized_requirements' => 'Prioritized requirements footnote',
      'funding' => 'Funding footnote',
    ];
    $values = array_fill_keys(array_keys($metrics), 125000);
    $values['prioritized_target'] = 25000;
    // Zero is a supplied value and must retain its footnote.
    $values['expected_reach'] = 0;
    foreach ([Plan::DATA_SOURCE_PLAN, Plan::DATA_SOURCE_GHO] as $source) {
      $plan->set('field_footnotes', $footnotes);
      $this->setPlanMetricValues($values, $source);
      foreach ($metrics as $metric => $text) {
        foreach (['auto', 'raw'] as $formatting) {
          $item = $plugin->getItemTypePluginForColumn([
            'item_type' => 'plan_metric_data',
            'config' => ['metric' => $metric, 'formatting' => $formatting],
          ]);
          $build = $item->getRenderArray();
          $this->assertSame($source, $item->getDataAttributes()['data-plan-data-source']);
          $this->assertSame($text, $build['tooltips']['#tooltips'][0]['#tooltip']['#plain_text']);
          $this->assertCount(1, $build['tooltips']['#tooltips']);
          $this->assertContains('base_object:' . $plan->id(), $build['#cache']['tags']);
          $this->assertContains('plan_id:' . $plan->getSourceId(), $build['#cache']['tags']);
          if ($formatting === 'raw') {
            $this->assertSame((string) $values[$metric], $build['content']['#plain_text']);
          }
          else {
            $value_key = in_array($metric, ['requirements', 'prioritized_requirements', 'funding']) ? '#value' : '#amount';
            $this->assertSame($values[$metric], $build['content'][$value_key]);
          }
          $markup = (string) $this->container->get('renderer')->renderInIsolation($build);
          $this->assertStringContainsString('data-tippy-content=', $markup);
          $this->assertStringContainsString('tooltip-wrapper', $markup);
          $this->assertStringNotContainsString('<note>', $markup);
          $this->assertStringContainsString($metric === 'in_need' ? 'PiN' : $text, $markup);
        }
      }

      // Prioritized figures must not borrow the standard figures' footnotes.
      $plan->set('field_footnotes', [
        ['property' => 'target', 'footnote' => 'Target footnote'],
        ['property' => 'requirements', 'footnote' => 'Requirements footnote'],
      ]);
      foreach (['prioritized_target', 'prioritized_requirements', 'latest_reach'] as $metric) {
        $item = $plugin->getItemTypePluginForColumn([
          'item_type' => 'plan_metric_data',
          'config' => ['metric' => $metric],
        ]);
        $this->assertArrayNotHasKey('tooltips', $item->getRenderArray());
      }
    }

    $plan->set('field_footnotes', []);
    foreach (array_keys($metrics) as $metric) {
      $item = $plugin->getItemTypePluginForColumn([
        'item_type' => 'plan_metric_data',
        'config' => ['metric' => $metric],
      ]);
      $this->assertArrayNotHasKey('tooltips', $item->getRenderArray());
    }
  }

  /**
   * Tests new footnote inputs preserve existing property assignments on save.
   */
  public function testPlanFootnoteWidget(): void {
    $this->installPlanFootnotesField();
    $notes = [
      'in_need' => 'PiN footnote',
      'target' => 'Target footnote',
      'estimated_reach' => 'Expected reach footnote',
      'requirements' => 'Requirements footnote',
      'funding' => 'Funding footnote',
    ];
    $plan = $this->createPlanBaseObject();
    foreach ($notes as $property => $text) {
      $plan->get('field_footnotes')->appendItem(['property' => $property, 'footnote' => $text]);
    }
    $plan->save();
    $items = $plan->get('field_footnotes');
    $widget = $this->container->get('plugin.manager.field.widget')->getInstance([
      'field_definition' => $items->getFieldDefinition(),
      'configuration' => ['type' => 'ghi_footnotes'],
    ]);
    $form = ['#parents' => []];
    $form_state = new FormState();
    $element = $widget->form($items, $form, $form_state);
    $labels = [
      'prioritized_target' => 'Prioritized target',
      'prioritized_requirements' => 'Prioritized requirements',
    ];
    $submitted = [];
    foreach ($element['widget']['#rows'] as $row) {
      $property = $row['property']['data']['#value'];
      $this->assertSame($notes[$property] ?? '', $row['footnote']['data']['#value']);
      if (isset($labels[$property])) {
        $this->assertSame($labels[$property], $row['property_label']['data']['#markup']);
        $notes[$property] = $labels[$property] . ' footnote';
      }
      $submitted[] = ['property' => $property, 'footnote' => $notes[$property]];
    }
    $this->assertCount(7, $submitted);
    $form_state->setValue('field_footnotes', $submitted);
    $widget->extractFormValues($items, $form, $form_state);
    $plan->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('base_object');
    $storage->resetCache([$plan->id()]);
    $saved_notes = $storage->load($plan->id())->get('field_footnotes')->getValue();
    $this->assertEquals($notes, array_column($saved_notes, 'footnote', 'property'));
  }

  /**
   * Tests calculated figures retain relevant notes without duplicating text.
   */
  public function testCalculatedPlanMetricFootnotes(): void {
    $this->installPlanFootnotesField();
    $this->setPlanMetricValues(['in_need' => 100, 'target' => 80, 'requirements' => 1000, 'funding' => 400]);
    $plugin = $this->getBlockPlugin();
    $plan = $plugin->getContextValue('plan');
    $plan->set('field_footnotes', [
      ['property' => 'in_need', 'footnote' => 'PiN footnote'],
      ['property' => 'target', 'footnote' => 'Target footnote'],
      ['property' => 'requirements', 'footnote' => 'Financial footnote'],
      ['property' => 'funding', 'footnote' => 'Financial footnote'],
    ]);
    $configuration = [
      'metric' => 'target',
      'processing' => 'calculated',
      'metric_2' => 'in_need',
      'calculation' => 'percentage',
    ];
    $item = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => $configuration,
    ]);
    $build = $item->getRenderArray();
    $this->assertSame(80.0, $build['content']['#percent']);
    $this->assertSame(['Target footnote', 'PiN footnote'], array_column(array_column($build['tooltips']['#tooltips'], '#tooltip'), '#plain_text'));

    $plugin = $this->createBlockPlugin('plan_headline_figures', [
      'key_figures' => [
        'items' => [
          ['id' => 0, 'item_type' => 'item_group', 'config' => ['label' => 'Population']],
          ['id' => 1, 'item_type' => 'plan_metric_data', 'config' => $configuration, 'pid' => 0],
        ],
      ],
    ], $plugin->getContexts());
    $block_build = $plugin->buildContent();
    $figure = $block_build[0]['#tabs'][0]['items']['#items'][0];
    $this->assertTrue($figure[0]['content']['#compact_precision']);
    $this->assertCount(2, $figure[0]['tooltips']['#tooltips']);
    $this->assertContains('base_object:' . $plan->id(), $block_build['#cache']['tags']);
    $this->assertContains('plan_id:' . $plan->getSourceId(), $block_build['#cache']['tags']);

    $item = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => ['metric_2' => 'target'] + $configuration,
    ]);
    $this->assertCount(1, $item->getRenderArray()['tooltips']['#tooltips']);

    foreach (['coverage', 'funding_gap'] as $metric) {
      $item = $plugin->getItemTypePluginForColumn([
        'item_type' => 'plan_metric_data',
        'config' => ['metric' => $metric],
      ]);
      $tooltips = $item->getRenderArray()['tooltips']['#tooltips'];
      $this->assertCount(1, $tooltips);
      $this->assertSame('Financial footnote', $tooltips[0]['#tooltip']['#plain_text']);
    }

    $plan->set('field_footnotes', [
      ['property' => 'requirements', 'footnote' => 'Requirements footnote'],
      ['property' => 'funding', 'footnote' => 'Funding footnote'],
    ]);
    foreach (['coverage', 'funding_gap'] as $metric) {
      $item = $plugin->getItemTypePluginForColumn([
        'item_type' => 'plan_metric_data',
        'config' => ['metric' => $metric],
      ]);
      $tooltips = $item->getRenderArray()['tooltips']['#tooltips'];
      $this->assertSame(['Requirements footnote', 'Funding footnote'], array_column(array_column($tooltips, '#tooltip'), '#plain_text'));
    }

    $plan->set('field_footnotes', [['property' => 'target', 'footnote' => 'Target footnote']]);
    $this->setPlanMetricValues(['target' => 80]);
    $item = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => $configuration,
    ]);
    $this->assertArrayNotHasKey('tooltips', $item->getRenderArray());
  }

  /**
   * Tests calculations and formatting for source-aware plan metrics.
   */
  public function testCalculatedPlanMetricData(): void {
    $this->setPlanMetricValues([
      'in_need' => 100,
      'target' => 80,
      'expected_reach' => 0,
      'requirements' => 1000,
      'funding' => 400,
    ]);

    $plugin = $this->getBlockPlugin([
      'key_figures' => [
        'items' => [
          [
            'id' => 0,
            'item_type' => 'item_group',
            'config' => ['label' => 'Population'],
          ],
          [
            'id' => 1,
            'item_type' => 'plan_metric_data',
            'config' => [
              'metric' => 'target',
              'processing' => 'calculated',
              'metric_2' => 'in_need',
              'calculation' => 'percentage',
              'formatting' => 'auto',
            ],
            'pid' => 0,
          ],
        ],
      ],
    ]);

    $build = $plugin->buildContent();
    $item = $build[0]['#tabs'][0]['items']['#items'][0];
    $this->assertSame(0.8, $item['#wrapper_attributes']['data-raw-value']);
    $this->assertSame('in_need', $item['#wrapper_attributes']['data-secondary-metric-type']);
    $this->assertSame('percentage', $item['#wrapper_attributes']['data-calculation']);
    $this->assertSame('hpc_percent', $item[0]['#theme']);
    $this->assertSame(80.0, $item[0]['#percent']);

    $calculations = [
      'addition' => 180,
      'substraction' => -20,
      'division' => 0.8,
      'percentage' => 0.8,
    ];
    foreach ($calculations as $calculation => $expected) {
      $item_type = $plugin->getItemTypePluginForColumn([
        'item_type' => 'plan_metric_data',
        'config' => [
          'metric' => 'target',
          'processing' => 'calculated',
          'metric_2' => 'in_need',
          'calculation' => $calculation,
        ],
      ]);
      $this->assertSame($expected, $item_type->getValue());
    }

    $division_by_zero = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => [
        'metric' => 'in_need',
        'processing' => 'calculated',
        'metric_2' => 'expected_reach',
        'calculation' => 'division',
      ],
    ]);
    $this->assertNull($division_by_zero->getValue());

    $missing_operand = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => [
        'metric' => 'target',
        'processing' => 'calculated',
        'metric_2' => 'latest_reach',
        'calculation' => 'addition',
      ],
    ]);
    $this->assertNull($missing_operand->getValue());

    $invalid_calculation = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => [
        'metric' => 'target',
        'processing' => 'calculated',
      ],
    ]);
    $errors = $invalid_calculation->getConfigurationErrors();
    $this->assertContains('No second plan-level metric configured', $errors);
    $this->assertContains('No calculation configured', $errors);

    $coverage = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => ['metric' => 'coverage'],
    ]);
    $this->assertSame(0.4, $coverage->getValue());
    $this->assertSame(40.0, $coverage->getRenderArray()['#percent']);

    $funding_gap = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => ['metric' => 'funding_gap'],
    ]);
    $this->assertSame(600, $funding_gap->getValue());
    $this->assertSame('hpc_currency', $funding_gap->getRenderArray()['#theme']);
    $this->assertNull($funding_gap->getRenderArray()['#decimals']);

    $financial_metric = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => ['metric' => 'original_requirements'],
    ]);
    $form = $financial_metric->buildForm([
      '#parents' => ['config'],
      '#array_parents' => ['config'],
    ], new FormState());
    $this->assertSame(['Population data', 'Financial data'], array_keys($form['metric']['#options']));
    $this->assertSame('Original requirements ($)', (string) $form['metric']['#options']['Financial data']['original_requirements']);
    $this->assertSame('Funding gap ($)', (string) $form['metric']['#options']['Financial data']['funding_gap']);
    $this->assertSame('Funding coverage (%)', (string) $form['metric']['#options']['Financial data']['coverage']);
    $this->assertStringContainsString("Available values depend on the plan's configured metric source. Funding always uses imported FTS data. Missing values are shown as “No data”.", (string) $form['metric']['#title']);
    $this->assertStringContainsString('plan-metric-form-label', (string) $form['metric']['#title']);
    $this->assertStringContainsString('material-symbol-help', (string) $form['metric']['#title']);
    $this->assertStringContainsString('Plan metric source', (string) $form['metric_source']['#title']);
    $this->assertStringNotContainsString('Prioritized metric source override', (string) $form['metric_source']['#title']);
    $this->assertStringContainsString('Metric sources are plan-wide settings. Change them on the Plan metrics tab of the plan base object.', (string) $form['metric_source']['#title']);
    $this->assertStringContainsString('material-symbol-help', (string) $form['metric_source']['#title']);
    $this->assertSame('Country Module', (string) $form['metric_source']['#markup']);
    $this->assertSame('No value is currently available for this metric.', (string) $form['value_preview']['#description']);
    $this->assertSame('Original requirements', (string) $financial_metric->getDefaultLabel());
    $this->assertSame('Unmet', (string) $financial_metric->getDefaultLabel('funding_gap'));
    $this->assertSame('% Funded', (string) $financial_metric->getDefaultLabel('coverage'));

    $override_plan = $this->createMock(Plan::class);
    $override_plan->method('getSourceId')->willReturn(123);
    $override_plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $override_plan->method('getPrioritizedDataSourceOverride')->willReturn(Plan::DATA_SOURCE_GHO);
    $calculated_metric = $plugin->getItemTypePluginForColumn([
      'item_type' => 'plan_metric_data',
      'config' => [
        'metric' => 'target',
        'processing' => 'calculated',
        'metric_2' => 'prioritized_target',
        'calculation' => 'percentage',
      ],
    ]);
    $calculated_metric->setContextValue('plan_object', $override_plan);
    $form = $calculated_metric->buildForm([
      '#parents' => ['config'],
      '#array_parents' => ['config'],
    ], new FormState());
    $this->assertStringContainsString('Plan metric source / Prioritized metric source override', (string) $form['metric_source']['#title']);
    $this->assertSame('Country Module / GHO', (string) $form['metric_source']['#markup']);

  }

  /**
   * Tests percent headline figures trim insignificant decimals.
   */
  public function testPercentHeadlineFiguresTrimInsignificantDecimals() {
    $flow_search_query = $this->prophesize(FlowSearchQuery::class);
    $flow_search_query->setPlaceholder(Argument::cetera())->willReturn(NULL);

    $endpoint_query_manager = $this->prophesize(EndpointQueryManager::class);
    $endpoint_query_manager->createInstance('flow_search_query')->willReturn($flow_search_query->reveal());

    $fabric_query_manager = $this->prophesize(FabricQueryManager::class);
    $fabric_query_manager->hasDefinition(Argument::any())->willReturn(FALSE);
    $fabric_query_manager->createInstance('governing_entity')->willReturn($this->prophesize(GoverningEntityQuery::class)->reveal());
    $fabric_query_manager->createInstance('attachment')->willReturn($this->prophesize(AttachmentQuery::class)->reveal());

    $container = \Drupal::getContainer();
    $container->set('plugin.manager.endpoint_query_manager', $endpoint_query_manager->reveal());
    $container->set('plugin.manager.fabric_query_manager', $fabric_query_manager->reveal());
    \Drupal::setContainer($container);

    $plugin = $this->getBlockPlugin([
      'key_figures' => [
        'items' => [
          [
            'id' => 0,
            'item_type' => 'item_group',
            'config' => [
              'label' => 'Funding',
            ],
          ],
          [
            'id' => 1,
            'item_type' => 'funding_data',
            'config' => [
              'data_type' => 'funding_coverage',
            ],
            'pid' => 0,
          ],
          [
            'id' => 2,
            'item_type' => 'label_value',
            'config' => [
              'label' => 'Reached',
              'value' => 0.3,
              'formatting' => 'percent',
            ],
            'pid' => 0,
          ],
        ],
      ],
    ]);

    $build = $plugin->buildContent();
    $items = $build[0]['#tabs'][0]['items']['#items'];

    $this->assertEquals('hpc_percent', $items[0][0]['content']['#theme']);
    $this->assertTrue($items[0][0]['content']['#compact_precision']);
    $this->assertEquals('hpc_percent', $items[1][0]['#theme']);
    $this->assertTrue($items[1][0]['#compact_precision']);
  }

  /**
   * Tests that missing headline funding renders as zero.
   */
  public function testMissingHeadlineFundingRendersZero(): void {
    $flow_search_query = $this->prophesize(FlowSearchQuery::class);
    $flow_search_query->setPlaceholder(Argument::cetera())->willReturn(NULL);

    $endpoint_query_manager = $this->prophesize(EndpointQueryManager::class);
    $endpoint_query_manager->createInstance('flow_search_query')->willReturn($flow_search_query->reveal());

    $fabric_query_manager = $this->prophesize(FabricQueryManager::class);
    $fabric_query_manager->hasDefinition(Argument::any())->willReturn(FALSE);
    $fabric_query_manager->createInstance('governing_entity')->willReturn($this->prophesize(GoverningEntityQuery::class)->reveal());
    $fabric_query_manager->createInstance('attachment')->willReturn($this->prophesize(AttachmentQuery::class)->reveal());

    $container = \Drupal::getContainer();
    $container->set('plugin.manager.endpoint_query_manager', $endpoint_query_manager->reveal());
    $container->set('plugin.manager.fabric_query_manager', $fabric_query_manager->reveal());
    \Drupal::setContainer($container);

    $plugin = $this->getBlockPlugin([
      'key_figures' => [
        'items' => [
          [
            'id' => 0,
            'item_type' => 'item_group',
            'config' => [
              'label' => 'Funding',
            ],
          ],
          [
            'id' => 1,
            'item_type' => 'funding_data',
            'config' => [
              'data_type' => 'funding_totals',
            ],
            'pid' => 0,
          ],
        ],
      ],
    ]);

    $build = $plugin->buildContent();
    $item = $build[0]['#tabs'][0]['items']['#items'][0];

    $this->assertSame(0, $item['#wrapper_attributes']['data-raw-value']);
    $this->assertNotContains('not-available', $item['#wrapper_attributes']['class']);
    $this->assertSame(0, $item[0]['content']['#value']);
  }

  /**
   * Tests the block forms.
   */
  public function testBlockForms() {
    $plugin = $this->getBlockPlugin();

    $form_state = new FormState();
    $form_state->set('block', $plugin);

    // Test the key figures form.
    $key_figures_form = $plugin->keyFiguresForm([], $form_state);
    $this->assertArrayHasKey('items', $key_figures_form);

    // Test the display form.
    $display_form = $plugin->displayForm([], $form_state);
    $this->assertArrayHasKey('comment', $display_form);
  }

  /**
   * Tests the config validation and fixing method.
   */
  public function testConfigValidation() {
    $plugin = $this->getBlockPlugin(FALSE);
    $errors = $plugin->getConfigErrors();
    $this->assertIsArray($errors);
    $this->assertCount(1, $errors);
    $this->assertEquals('No configured items', $errors[0]);
    $conf = $plugin->getBlockConfig();
    $plugin->fixConfigErrors();
    $this->assertEquals($conf, $plugin->getBlockConfig());

    $plugin = $this->getBlockPlugin();
    $errors = $plugin->getConfigErrors();
    $this->assertIsArray($errors);
    $this->assertEmpty($errors);
    $conf = $plugin->getBlockConfig();
    $plugin->fixConfigErrors();
    $this->assertEquals($conf, $plugin->getBlockConfig());
  }

  /**
   * Tests preview errors for figures using another plan's attachment.
   */
  public function testCrossPlanAttachmentLabels(): void {
    $attachment = $this->prophesize(Attachment::class);
    $attachment->getPlanId()->willReturn(1505);
    $query = $this->prophesize(AttachmentQuery::class);
    $query->getAttachment(123)->willReturn($attachment->reveal());
    $manager = $this->prophesize(FabricQueryManager::class);
    $manager->hasDefinition(Argument::any())->willReturn(FALSE);
    $manager->createInstance('attachment')->willReturn($query->reveal());
    $manager->createInstance('attachment_prototype')->willReturn($this->prophesize(AttachmentPrototypeQuery::class)->reveal());
    $this->container->set('plugin.manager.fabric_query_manager', $manager->reveal());

    $figure = [
      'attachment' => ['attachment_id' => 123],
      'data_point' => [
        'data_points' => [['metric_type' => 'cumulative_reach']],
        'label' => '',
      ],
    ];
    $labeled_figure = $figure;
    $labeled_figure['data_point']['label'] = '% People Reached';
    $plugin = $this->createBlockPlugin('plan_headline_figures', [
      'key_figures' => [
        'items' => [
          ['id' => 0, 'item_type' => 'attachment_data', 'config' => $figure],
          ['id' => 1, 'item_type' => 'attachment_data', 'config' => $labeled_figure],
        ],
      ],
    ], $this->getPlanSectionContexts(['field_original_id' => 1275]));

    $error = 'Configured attachment is not available in the context of the current plan';
    $this->assertSame("Attachment data: $error<br />% People Reached: $error", implode('<br />', $plugin->getConfigErrors()));
  }

  /**
   * Get a block plugin.
   *
   * @return \Drupal\ghi_blocks\Plugin\Block\Plan\PlanHeadlineFigures
   *   The block plugin.
   */
  private function getBlockPlugin($configuration = []) {
    if ($configuration === FALSE) {
      $configuration = [];
    }
    elseif (empty($configuration)) {
      $configuration = [
        'key_figures' => [
          'items' => [
            [
              'id' => 0,
              'item_type' => 'item_group',
              'config' => [
                'label' => 'Population',
              ],
            ],
            [
              'id' => 1,
              'item_type' => 'label_value',
              'config' => [
                'label' => 'Label',
                'value' => 100,
              ],
              'pid' => 0,
            ],
          ],
        ],
      ];
    }
    $contexts = $this->getPlanSectionContexts();
    return $this->createBlockPlugin('plan_headline_figures', $configuration ?: [], $contexts);
  }

  /**
   * Installs a predictable plan metric resolver for the current test.
   */
  private function setPlanMetricValues(array $values, string $source = Plan::DATA_SOURCE_GHO): void {
    $resolver = $this->createMock(PlanMetricResolver::class);
    $resolver->method('resolve')->willReturnCallback(function (array $plans) use ($values, $source): array {
      $plan_id = array_key_first($plans);
      return [$plan_id => new PlanMetricValues($source, $values, cacheTags: ['plan_id:' . $plan_id])];
    });
    $container = \Drupal::getContainer();
    $container->set('ghi_plans.plan_metric_resolver', $resolver);
    \Drupal::setContainer($container);
  }

  /**
   * Replaces the base fixture's placeholder with the actual footnotes field.
   */
  private function installPlanFootnotesField(): void {
    $config = (new FileStorage($this->root . '/../config'))->read('field.field.base_object.plan.field_footnotes');
    FieldStorageConfig::loadByName('base_object', 'field_footnotes')->delete();
    $storage = FieldStorageConfig::create([
      'entity_type' => 'base_object',
      'field_name' => 'field_footnotes',
      'type' => 'ghi_footnotes',
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
    ]);
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'plan',
      'label' => 'Footnotes',
      'settings' => $config['settings'],
    ])->save();
  }

}
