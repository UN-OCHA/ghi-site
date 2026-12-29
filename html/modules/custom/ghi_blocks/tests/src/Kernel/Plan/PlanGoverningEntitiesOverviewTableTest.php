<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Plan;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Session\UserSession;
use Drupal\Core\Url;
use Drupal\ghi_blocks\Controller\BlockPreviewController;
use Drupal\ghi_blocks\Interfaces\DeprecatedBlockInterface;
use Drupal\ghi_blocks\Plugin\Block\Plan\PlanGoverningEntitiesOverviewTable;
use Drupal\ghi_blocks\Preview\BlockPreviewStateManager;
use Drupal\ghi_plans\ApiObjects\Entities\GoverningEntity;
use Drupal\ghi_plans\ApiObjects\Prototypes\AttachmentPrototype;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentPrototypeQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\EntityQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\EntityPrototypeQuery;
use Drupal\ghi_subpages\SubpageManager;
use Drupal\layout_builder\Event\SectionComponentBuildRenderArrayEvent;
use Drupal\layout_builder\EventSubscriber\BlockComponentRenderArray;
use Drupal\layout_builder\Plugin\SectionStorage\SectionStorageBase;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\NodeInterface;
use Drupal\Tests\ghi_blocks\Kernel\PlanBlockKernelTestBase;
use Drupal\Tests\ghi_subpages\Traits\SubpageTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Prophecy\Argument;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests discovery, configuration and rendering of the combined overview table.
 *
 * @group ghi_blocks
 */
class PlanGoverningEntitiesOverviewTableTest extends PlanBlockKernelTestBase {

  use SubpageTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_subpages', 'block'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createSubpageContentTypes();
    $this->createBaseObjectType(['id' => 'governing_entity']);
  }

  /**
   * Newly configured instances start with the name column only.
   */
  public function testEmptyDefaultsAndFinancialOnlyContext(): void {
    $plugin = $this->createOverviewTable();
    $this->assertSame([], $plugin->getBlockConfig()['table']['columns']);
    $form_state = (new FormState())->set('block', $plugin)->set('current_subform', 'table');
    $form = $plugin->tableForm([], $form_state);
    $this->assertSame(['entity_name'], array_column($form['columns']['#default_value'], 'item_type'));
    $this->assertSame([], $plugin->getConfigErrors());
    $this->assertArrayNotHasKey('spark_line_chart', $form['columns']['#allowed_item_types']);
    $this->assertArrayHasKey('funding_data', $form['columns']['#allowed_item_types']);
    $before = $plugin->getBlockConfig();
    $plugin->fixConfigErrors();
    $this->assertSame($before, $plugin->getBlockConfig());
  }

  /**
   * Data and display settings survive submission from the reorganized tabs.
   */
  public function testConfigurationTabSubmission(): void {
    $plugin = $this->createOverviewTable();
    $this->assertSame('data', $plugin->getDefaultSubform(TRUE));
    $this->assertSame('display', $plugin->getTitleSubform());
    $form_state = (new FormState())->set('block', $plugin)->set('current_subform', 'display');
    $display = $plugin->displayForm([], $form_state);
    $this->assertNull($display['soft_limit']['#default_value']);
    $this->assertArrayNotHasKey('hide_target_values_for_projects', $display);

    $data = ['include_unpublished_clusters' => TRUE];
    $columns = [['item_type' => 'entity_name', 'config' => ['label' => 'Sector']]];
    $form_state->setTemporaryValue('data', $data);
    $form_state->setTemporaryValue('table', ['columns' => $columns]);
    $form_state->setValues([
      'display' => [
        'label' => 'Custom overview',
        'label_display' => TRUE,
        'soft_limit' => '',
        'include_cluster_not_reported' => TRUE,
        'include_shared_funding' => TRUE,
      ],
    ]);
    $trigger = ['#parents' => ['actions', 'submit']];
    $form_state->setTriggeringElement($trigger);
    $plugin->blockSubmit(['actions' => ['submit' => $trigger]], $form_state);
    $configuration = $plugin->getConfiguration();
    $this->assertSame('Custom overview', $configuration['label']);
    $this->assertTrue($configuration['hpc']['data']['include_unpublished_clusters']);
    $this->assertTrue($configuration['hpc']['display']['include_cluster_not_reported']);
    $this->assertTrue($configuration['hpc']['display']['include_shared_funding']);
    $this->assertArrayNotHasKey('base', $configuration['hpc']);
    $this->assertSame($columns, $configuration['hpc']['table']['columns']);

    $reopened = $this->createOverviewTable($configuration['hpc']);
    $this->assertSame('table', $reopened->getDefaultSubform());
    $form_state = (new FormState())->set('block', $reopened)->set('current_subform', 'display');
    $display = $reopened->displayForm([], $form_state);
    $this->assertSame('', $display['soft_limit']['#default_value']);
    $this->assertTrue($display['include_cluster_not_reported']['#default_value']);
    $this->assertTrue($display['include_shared_funding']['#default_value']);
    $form_state->set('current_subform', 'data');
    $data_form = $reopened->dataForm([], $form_state);
    $this->assertSame(['prototype_id', 'include_unpublished_clusters', 'cluster_restrict'], array_keys($data_form));
    $this->assertSame('Attachment prototype', (string) $data_form['prototype_id']['#title']);
    $this->assertArrayNotHasKey('include_non_caseloads', $data_form);
    $this->assertArrayNotHasKey('include_non_caseloads', $plugin->getBlockConfig()['data']);
    $this->assertTrue($data_form['include_unpublished_clusters']['#default_value']);
  }

  /**
   * Legacy instances survive while only the new table remains in the picker.
   */
  public function testLegacyPickerFiltering(): void {
    $manager = $this->container->get('plugin.manager.block');
    $definitions = array_intersect_key($manager->getDefinitions(), array_flip([
      'plan_governing_entities_table',
      'plan_governing_entities_caseloads_table',
      'plan_governing_entities_overview_table',
    ]));
    $this->assertCount(3, $definitions);
    ghi_blocks_plugin_filter_block__layout_builder_alter($definitions, []);
    $this->assertSame(['plan_governing_entities_overview_table'], array_keys($definitions));
    foreach (['plan_governing_entities_table', 'plan_governing_entities_caseloads_table'] as $id) {
      $plugin = $manager->createInstance($id);
      $this->assertInstanceOf(DeprecatedBlockInterface::class, $plugin);
    }
  }

  /**
   * A name-only table works without a caseload or financial data source.
   */
  public function testNameOnlyRenderingAndDownload(): void {
    $plugin = $this->createOverviewTable([
      'table' => [
        'columns' => [
          ['item_type' => 'entity_name', 'config' => ['label' => 'Sector']],
        ],
      ],
    ]);
    $this->assertSame([], $plugin->buildDownloadData()['rows']);
    $object = $this->createBaseObject(['type' => 'governing_entity', 'label' => 'Health']);
    $entity = new GoverningEntity((object) [
      'Id' => $object->getSourceId(),
      'Name' => 'Health',
      'Description' => NULL,
      'CustomReference' => 'HEA',
    ]);
    $query = $this->prophesize(EntityQuery::class);
    $query->getEntitiesForPlan(Argument::cetera())->willReturn([$entity]);
    $query->getCacheTags()->willReturn(['entities:test']);
    $plugin->setQueryHandler('entities', $query->reveal());
    $build = $plugin->buildContent();
    $this->assertCount(1, $build['#rows']);
    $this->assertFalse($build['#sortable']);
    $this->assertSame('Sector', $build['#header'][0]['data']);
    $this->assertSame('Health', $build['#rows'][0]['data'][0]['export_value']);
    $this->assertContains('entities:test', $build['#cache']['tags']);
    $download = $plugin->buildDownloadData();
    $this->assertEquals($build['#rows'], $download['rows']);
  }

  /**
   * Empty tables omit the entire block and reappear after data invalidation.
   */
  #[DataProvider('emptyOverviewLazyLoadingProvider')]
  public function testEmptyOverviewRendering(bool $lazy_load): void {
    $this->config('ghi_blocks.block_settings')->set('lazy_load', $lazy_load)->save();
    $plugin = $this->createOverviewTable([
      'table' => ['columns' => [['item_type' => 'entity_name', 'config' => ['label' => 'Sector']]]],
    ]);
    $plugin->setConfiguration(['uuid' => '10000000-0000-1000-a000-000000000000'] + $plugin->getConfiguration());
    $query = $this->prophesize(EntityQuery::class);
    $query->getEntitiesForPlan(Argument::cetera())->willReturn([]);
    $query->getCacheTags()->willReturn(['entities:empty-overview']);
    $plugin->setQueryHandler('entities', $query->reveal());

    $build = $plugin->build();
    $this->assertSame(['#cache'], array_keys($build));
    $this->assertContains('node_list', $build['#cache']['tags']);
    $this->assertContains('base_object_list', $build['#cache']['tags']);
    $this->assertContains('entities:empty-overview', $build['#cache']['tags']);
    $this->assertContains('url.path', $build['#cache']['contexts']);
    $this->assertSame($build, $plugin->build(), 'Cached empty output must also omit the title, downloads and wrappers.');

    $component = $this->createMock(SectionComponent::class);
    $component->method('getPlugin')->willReturn($plugin);
    $event = new SectionComponentBuildRenderArrayEvent($component, []);
    $subscriber = new BlockComponentRenderArray($this->container->get('current_user'));
    $subscriber->onBuildRender($event);
    $this->assertSame([], $event->getBuild());
    $this->assertContains('entities:empty-overview', $event->getCacheableMetadata()->getCacheTags());

    // Saving a new base object invalidates the empty result's list dependency.
    $object = $this->createBaseObject(['type' => 'governing_entity', 'label' => 'Health']);
    $entity = new GoverningEntity((object) [
      'Id' => $object->getSourceId(),
      'Name' => 'Health',
      'Description' => NULL,
      'CustomReference' => 'HEA',
    ]);
    $query->getEntitiesForPlan(Argument::cetera())->willReturn([$entity]);
    // Discard request-local values to exercise persistent cache invalidation.
    drupal_static_reset(PlanGoverningEntitiesOverviewTable::class . '::cache');
    $build = $plugin->build();
    $this->assertArrayHasKey('#download_links', $build);
    if ($lazy_load) {
      $this->assertArrayHasKey('#lazy_builder', $build['content']);
      $build = $plugin->doBuildContent();
    }
    $this->assertArrayHasKey('#title', $build);
    $this->assertSame('Health', $build[0]['#rows'][0]['data'][0]['export_value']);
  }

  /**
   * Provides the supported block loading modes.
   *
   * @return array
   *   Lazy loading settings.
   */
  public static function emptyOverviewLazyLoadingProvider(): array {
    return [
      'direct rendering' => [FALSE],
      'lazy loading enabled' => [TRUE],
    ];
  }

  /**
   * Empty canvas previews retain the editable Layout Builder placeholder.
   */
  public function testEmptyOverviewLayoutBuilderPreview(): void {
    $route_match = new RouteMatch('layout_builder.overrides.node.view', new Route('/layout/{section_storage}'), ['section_storage' => $this->createMock(SectionStorageBase::class)]);
    $this->container->set('current_route_match', $route_match);
    $this->config('ghi_blocks.block_settings')->set('lazy_load', TRUE)->save();
    $plugin = $this->createOverviewTable([
      'table' => ['columns' => [['item_type' => 'entity_name', 'config' => ['label' => 'Sector']]]],
    ]);
    $this->assertTrue($plugin->isLayoutBuilder());
    $build = $plugin->build();
    $this->assertSame(['#cache'], array_keys($build));
    $this->assertSame(0, $build['#cache']['max-age']);

    $component = $this->createMock(SectionComponent::class);
    $component->method('getPlugin')->willReturn($plugin);
    $event = new SectionComponentBuildRenderArrayEvent($component, [], TRUE);
    $subscriber = new BlockComponentRenderArray($this->container->get('current_user'));
    $subscriber->onBuildRender($event);
    $build = $event->getBuild();
    $this->assertSame('block', $build['#theme']);
    $this->assertTrue($build['#in_preview']);
    $this->assertStringContainsString('Placeholder for', (string) $build['content']['#markup']);
    $this->assertArrayHasKey('data-layout-content-preview-placeholder-label', $build['#attributes']);
    $this->assertSame(0, $event->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * Empty modal previews omit block chrome; populated previews still render.
   */
  public function testEmptyOverviewModalPreview(): void {
    $this->config('ghi_blocks.block_settings')->set('lazy_load', TRUE)->save();
    $plugin = $this->createOverviewTable([
      'table' => ['columns' => [['item_type' => 'entity_name', 'config' => ['label' => 'Sector']]]],
    ]);
    $plugin->setConfiguration([
      'uuid' => '10000000-0000-1000-a000-000000000000',
      'label' => 'Unsaved overview title',
      'label_display' => TRUE,
      'is_preview' => TRUE,
    ] + $plugin->getConfiguration());
    $block_manager = $this->createMock(BlockManagerInterface::class);
    $block_manager->method('createInstance')->willReturn($plugin);
    $manager = new BlockPreviewStateManager(
      $this->container->get('keyvalue.expirable'),
      $this->container->get('uuid'),
      $this->container->get('current_user'),
      $this->container->get('entity_type.manager'),
      $block_manager,
    );
    $this->container->set('ghi_blocks.preview_state_manager', $manager);
    $token = $manager->store($plugin);
    $controller = BlockPreviewController::create($this->container);
    $response = $controller->preview($token);
    $command = $response->getCommands()[0];
    $this->assertSame('replaceWith', $command['method']);
    $this->assertSame('[data-block-preview-state-token="' . $token . '"]', $command['selector']);
    $this->assertSame('', (string) $command['data']);
    $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    $this->assertSame(0, $plugin->build()['#cache']['max-age']);

    $object = $this->createBaseObject(['type' => 'governing_entity', 'label' => 'Health']);
    $entity = new GoverningEntity((object) [
      'Id' => $object->getSourceId(),
      'Name' => 'Health',
      'Description' => NULL,
      'CustomReference' => 'HEA',
    ]);
    $query = $this->prophesize(EntityQuery::class);
    $query->getEntitiesForPlan(Argument::cetera())->willReturn([$entity]);
    $query->getCacheTags()->willReturn([]);
    $plugin->setQueryHandler('entities', $query->reveal());
    $response = $controller->preview($token);
    $markup = (string) $response->getCommands()[0]['data'];
    $this->assertStringContainsString('Unsaved overview title', $markup);
    $this->assertStringContainsString('Health', $markup);
    $this->assertArrayNotHasKey('content', $plugin->build(), 'Modal previews render directly instead of using a lazy placeholder.');
  }

  /**
   * Import restores the Data point option before the Data tab is opened.
   */
  public function testImportedCaseloadSource(): void {
    $plugin = $this->createOverviewTable([
      'data' => ['prototype_id' => 99],
      'table' => [
        'columns' => [
          ['item_type' => 'entity_name', 'config' => ['label' => 'Sector']],
        ],
      ],
    ]);
    $prototype = $this->createMock(AttachmentPrototype::class);
    $prototype->method('id')->willReturn(10);
    $prototype->method('getType')->willReturn('caseload');
    $prototype->method('getFieldTypes')->willReturn(['target']);
    $query = $this->prophesize(AttachmentPrototypeQuery::class);
    $query->getDataPrototypesForPlan($plugin->getCurrentPlanId())->willReturn([10 => $prototype]);
    $plugin->setQueryHandler('attachment_prototype', $query->reveal());

    $plugin->fixConfigErrors();
    $this->assertSame(10, $plugin->getConfiguration()['hpc']['data']['prototype_id']);
    $state = (new FormState())->set('block', $plugin)->set('current_subform', 'table');
    $form = $plugin->tableForm([], $state);
    $this->assertSame($prototype, $form['columns']['#allowed_item_types']['data_point']['attachment_prototype']);
  }

  /**
   * A valid source without attachments supports population columns and rows.
   */
  public function testPopulationSourceWithoutCaseloads(): void {
    $plugin = $this->createOverviewTable([
      'data' => ['prototype_id' => 10],
      'table' => [
        'columns' => [
          ['item_type' => 'entity_name', 'config' => ['label' => 'Sector']],
          [
            'item_type' => 'data_point',
            'config' => [
              'label' => 'People targeted',
              'data_point' => [
                'data_points' => [['metric_type' => 'target']],
                'processing' => 'single',
                'formatting' => 'number',
              ],
            ],
          ],
        ],
      ],
    ]);
    $object = $this->createBaseObject(['type' => 'governing_entity', 'label' => 'Health']);
    $entity = $this->createMock(GoverningEntity::class);
    $entity->method('id')->willReturn((int) $object->getSourceId());
    $entity->method('getDisplayName')->willReturn('Health');
    $entity->method('getEntityTypeRefCode')->willReturn('CL');
    $query = $this->prophesize(EntityQuery::class);
    $query->getEntitiesForPlan(Argument::cetera())->willReturn([$entity]);
    $query->getCacheTags()->willReturn([]);
    $plugin->setQueryHandler('entities', $query->reveal());
    $attachment_query = $this->prophesize(AttachmentQuery::class);
    $attachment_query->getAttachmentsByObject(Argument::cetera())->willReturn([]);
    $attachment_query->getCacheTags()->willReturn(['caseloads:test']);
    $plugin->setQueryHandler('attachment', $attachment_query->reveal());
    $prototypes = [];
    $definitions = [
      10 => ['caseload', ['CL']],
      20 => ['indicator', ['CL']],
      30 => ['caseload', ['SO']],
    ];
    foreach ($definitions as $id => [$type, $ref_codes]) {
      $prototype = $this->createMock(AttachmentPrototype::class);
      $prototype->method('id')->willReturn($id);
      $prototype->method('getType')->willReturn($type);
      $prototype->method('getName')->willReturn('Population');
      $prototype->method('getEntityRefCodes')->willReturn($ref_codes);
      $prototype->method('getFieldTypes')->willReturn(['target']);
      $prototype->method('getFields')->willReturn(['target' => 'People targeted']);
      $prototype->method('getPlanningFields')->willReturn(['target' => 'People targeted']);
      $prototypes[$id] = $prototype;
    }
    $prototype_query = $this->prophesize(AttachmentPrototypeQuery::class);
    $prototype_query->getDataPrototypesForPlan($plugin->getCurrentPlanId())->willReturn($prototypes);
    $prototype_query->getCacheTags()->willReturn(['prototypes:test']);
    $plugin->setQueryHandler('attachment_prototype', $prototype_query->reveal());
    $this->assertSame([10 => $prototypes[10]], $plugin->getUniquePrototypes());
    $this->assertSame([], $plugin->getConfigErrors());
    $form_state = (new FormState())->set('block', $plugin)->set('current_subform', 'data');
    $form = $plugin->dataForm([], $form_state);
    $this->assertSame([10 => 'Population'], $form['prototype_id']['#options']);
    $build = $plugin->buildContent();
    $this->assertCount(1, $build['#rows']);
    $this->assertNull($build['#rows'][0]['data'][1]['export_value']);
    $this->assertSame('string', $build['#rows'][0]['data'][1]['excel_format']);
    $this->assertContains('prototypes:test', $build['#cache']['tags']);
    $this->assertContains('caseloads:test', $build['#cache']['tags']);
    $this->assertEquals($build['#rows'], $plugin->buildDownloadData()['rows']);
  }

  /**
   * The shared visibility setting also applies without population columns.
   */
  public function testClusterVisibility(): void {
    $object = $this->createBaseObject(['type' => 'governing_entity', 'label' => 'Health']);
    $entity = new GoverningEntity((object) [
      'Id' => $object->getSourceId(),
      'Name' => 'Health',
      'Description' => NULL,
      'CustomReference' => 'HEA',
    ]);
    $cases = [
      'published' => [TRUE, TRUE, FALSE, 1],
      'unpublished with editor access' => [FALSE, TRUE, FALSE, 0],
      'unpublished without access' => [FALSE, FALSE, FALSE, 0],
      'include unpublished' => [FALSE, FALSE, TRUE, 1],
      'published but inaccessible' => [TRUE, FALSE, FALSE, 0],
      'include inaccessible' => [TRUE, FALSE, TRUE, 1],
      'no subpage' => [NULL, FALSE, FALSE, 1],
    ];
    foreach ($cases as $case => [$published, $allowed, $include, $expected]) {
      $subpage = $this->createMock(NodeInterface::class);
      $subpage->method('isPublished')->willReturn($published ?? FALSE);
      $subpage->method('getCacheTags')->willReturn(['node:visibility']);
      $subpage->method('getCacheContexts')->willReturn([]);
      $subpage->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
      $subpage->method('access')->willReturnCallback(function ($operation, $account = NULL, $return_as_object = FALSE) use ($allowed) {
        return $return_as_object ? AccessResult::allowedIf($allowed)->addCacheContexts(['user.permissions']) : $allowed;
      });
      $subpage->method('toUrl')->willReturn(Url::fromUserInput('/node/1'));
      $manager = $this->createMock(SubpageManager::class);
      $manager->method('loadSubpagesForBaseObjects')->willReturn($published === NULL ? [] : [$object->id() => $subpage]);
      $this->container->set('ghi_subpages.manager', $manager);
      $plugin = $this->createOverviewTable([
        'data' => ['include_unpublished_clusters' => $include],
        'table' => ['columns' => [['item_type' => 'entity_name', 'config' => ['label' => 'Sector']]]],
      ]);
      $query = $this->prophesize(EntityQuery::class);
      $query->getEntitiesForPlan(Argument::cetera())->willReturn([$entity]);
      $query->getCacheTags()->willReturn([]);
      $plugin->setQueryHandler('entities', $query->reveal());
      $build = $plugin->buildContent();
      $this->assertCount($expected, $build['#rows'] ?? [], $case);
      $this->assertCount($expected, $plugin->buildDownloadData()['rows'], $case);
      if ($published !== NULL) {
        $this->assertContains('node:visibility', $build['#cache']['tags']);
        $this->assertContains('user.permissions', $build['#cache']['contexts']);
      }
      if (!$expected) {
        $block_build = $plugin->doBuildContent();
        $this->assertSame(['#cache'], array_keys($block_build), $case);
        $this->assertContains('node:visibility', $block_build['#cache']['tags']);
        $this->assertContains('user.permissions', $block_build['#cache']['contexts']);
      }
      if ($expected && !$allowed) {
        $this->assertArrayNotHasKey('#type', $build['#rows'][0]['data'][0]['data']);
      }
    }
  }

  /**
   * Tests submitted fields cannot impersonate another user's cache context.
   */
  public function testPostCannotOverrideAccountCacheContext(): void {
    $request = Request::create('/overview-cache-test');
    $request_stack = $this->container->get('request_stack');
    $request_stack->push($request);
    try {
      $plugin = $this->createOverviewTable();
      $current_user = $this->container->get('current_user');
      $keys = [];
      foreach ([123, 456] as $uid) {
        $current_user->setAccount(new UserSession(['uid' => $uid, 'roles' => ['authenticated']]));
        $request->setMethod($uid === 123 ? 'GET' : 'POST');
        $request->request->replace($uid === 123 ? [] : ['account' => '123']);
        $parts = $this->callPrivateMethod($plugin, 'getContentCacheKeyParts');
        $keys[] = $plugin->getCacheKey($parts, NULL, 'doBuildContent');
      }
      $this->assertNotSame($keys[0], $keys[1], 'A submitted account ID must not reuse another user\'s cached content.');
    }
    finally {
      $request_stack->pop();
    }
  }

  /**
   * Create the actual plugin with mocked remote query dependencies.
   */
  private function createOverviewTable(array $configuration = []): PlanGoverningEntitiesOverviewTable {
    $plugin = $this->createBlockPlugin('plan_governing_entities_overview_table', $configuration, $this->getPlanSectionContexts());
    $query = $this->prophesize(EntityQuery::class);
    $query->getEntitiesForPlan(Argument::cetera())->willReturn([]);
    $query->getCacheTags()->willReturn([]);
    $plugin->setQueryHandler('entities', $query->reveal());
    $prototype_query = $this->prophesize(EntityPrototypeQuery::class);
    $prototype_query->getPlanPrototype(Argument::any())->willReturn(NULL);
    $prototype_query->getCacheTags()->willReturn([]);
    $plugin->setQueryHandler('entity_prototype', $prototype_query->reveal());
    $attachment_query = $this->prophesize(AttachmentQuery::class);
    $attachment_query->getCacheTags()->willReturn([]);
    $attachment_query->getAttachmentsByObject(Argument::cetera())->shouldNotBeCalled();
    $plugin->setQueryHandler('attachment', $attachment_query->reveal());
    $attachment_prototype_query = $this->prophesize(AttachmentPrototypeQuery::class);
    $attachment_prototype_query->getDataPrototypesForPlan(Argument::any())->willReturn([]);
    $attachment_prototype_query->getCacheTags()->willReturn([]);
    $plugin->setQueryHandler('attachment_prototype', $attachment_prototype_query->reveal());
    return $plugin;
  }

}
