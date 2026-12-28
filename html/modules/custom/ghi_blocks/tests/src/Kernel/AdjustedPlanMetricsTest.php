<?php

namespace Drupal\Tests\ghi_blocks\Kernel;

use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\ghi_base_objects\Plugin\FabricQuery\CountryQuery;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_plans\ApiObjects\Facts\GhoFact;
use Drupal\ghi_plans\ApiObjects\Plan;
use Drupal\ghi_plans\Entity\Plan as PlanEntity;
use Drupal\ghi_plans\PlanMetricResolver;
use Drupal\ghi_plans\Plugin\EndpointQuery\FlowSearchQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentPrototypeQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\GhoFactQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\GoverningEntityQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\PlanOverviewQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\PlanQuery;
use Drupal\hpc_api\ApiObjects\Types\PlanType;
use Drupal\hpc_api\Query\EndpointQueryManager;
use Drupal\hpc_api\Query\FabricQueryManager;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests consistent adjusted requirements and coverage across plan consumers.
 */
#[Group('ghi_blocks')]
class AdjustedPlanMetricsTest extends PlanBlockKernelTestBase {

  /**
   * Tests normalized and legacy headline figures and historical plan rows.
   */
  #[DataProvider('requirementsProvider')]
  public function testHeadlineFiguresAndTrends(?float $adjusted, float $requirements, float $coverage): void {
    [$contexts] = $this->createPlanMetricsFixture($adjusted);
    $block = $this->createBlockPlugin('plan_headline_figures', [], $contexts);
    $context = $block->getBlockContext();
    foreach (['requirements' => $requirements, 'coverage' => $coverage / 100, 'funding_gap' => $requirements - 300000] as $metric => $expected) {
      $item = $block->getItemTypePluginForColumn([
        'item_type' => 'plan_metric_data',
        'config' => ['metric' => $metric],
      ], $context);
      $this->assertSame($expected, $item->getValue());
      $this->assertContains('plan_id:10', $item->getCacheTags());
    }
    $legacy_values = [
      'current_requirements' => $requirements,
      'funding_coverage' => $coverage,
      'funding_gap' => $requirements - 300000,
    ];
    foreach ($legacy_values as $type => $expected) {
      $item = $block->getItemTypePluginForColumn([
        'item_type' => 'funding_data',
        'config' => ['data_type' => $type],
      ], $context);
      $this->assertSame($expected, $item->getValue());
      $tags = $item->getRenderArray()['#cache']['tags'];
      $this->assertContains('plan_id:10', $tags);
      $this->assertContains('gho_year_list', $tags);
    }

    $trends = $this->createBlockPlugin('plan_caseload_trends_table', [], $contexts);
    $rows = $this->callPrivateMethod($trends, 'buildSourceData');
    $this->assertCount(1, $rows);
    $this->assertSame($requirements, $rows[0]['requirements']);
    $this->assertSame($coverage, $rows[0]['coverage']);
    $this->assertSame(800.0, $rows[0]['in_need']);
    $this->assertSame(400.0, $rows[0]['target']);
    $this->assertSame(250.0, $rows[0]['prioritized_target']);
    $this->assertSame(300000.0, $rows[0]['prioritized_requirements']);
  }

  /**
   * Tests publication invalidates cached legacy figures in both directions.
   */
  #[DataProvider('publicationStatusProvider')]
  public function testLegacyHeadlineCacheInvalidation(bool $published): void {
    [$contexts] = $this->createPlanMetricsFixture(600000.0);
    $year = GhoYear::load(2027);
    if (!$published) {
      $year->setUnpublished()->save();
    }
    $this->config('hpc_api.settings')->set('cache_lifetime', 3600)->save();
    // A normalized figure in the same block would mask missing cache tags.
    $block = $this->createBlockPlugin('plan_headline_figures', [
      'key_figures' => [
        'items' => [
          ['id' => 0, 'item_type' => 'item_group', 'config' => ['label' => 'Funding']],
          ['id' => 1, 'pid' => 0, 'item_type' => 'funding_data', 'config' => ['data_type' => 'current_requirements']],
        ],
      ],
    ], $contexts);
    $build = $block->doBuildContent();
    $this->assertEquals($published ? 600000 : 0, $build[0]['#tabs'][0]['items']['#items'][0][0]['content']['#value']);
    $key = $block->getCacheKey($this->callPrivateMethod($block, 'getContentCacheKeyParts'), NULL, 'doBuildContent');
    $cache = $this->container->get('cache.default');
    $this->assertNotFalse($cache->get($key));

    $published ? $year->setUnpublished() : $year->setPublished();
    $year->save();
    $this->assertFalse($cache->get($key));
  }

  /**
   * Provides the initial status for each publication transition.
   */
  public static function publicationStatusProvider(): array {
    return [
      'withdraw published figures' => [TRUE],
      'publish previously hidden figures' => [FALSE],
    ];
  }

  /**
   * Tests that public exports only link to publicly accessible operations.
   */
  public function testDownloadOperationLink(): void {
    [$contexts, $overview] = $this->createPlanMetricsFixture(600000.0);
    $section = $contexts['node']->getContextValue();
    $section->setUnpublished()->save();
    $table = $this->createBlockPlugin('global_plan_table', [], [
      'year' => new Context(new ContextDefinition('string'), '2027'),
    ]);
    $this->setPrivateProperty($table, 'queryHandlers', ['plans_overview' => $overview]);
    $row = $table->buildDownloadData()['rows'][10];
    $this->assertSame(600000, $row['requirements']['data-raw-value']);
    $this->assertNull($row['link_ha']['data']);

    $anonymous = Role::load('anonymous') ?? Role::create(['id' => 'anonymous', 'label' => 'Anonymous']);
    $anonymous->grantPermission('access content')->save();
    $section->setPublished()->save();
    $this->assertSame('https://humanitarianaction.info' . $section->toUrl()->toString(), $table->buildDownloadData()['rows'][10]['link_ha']['data']);

    $anonymous->revokePermission('access content')->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertNull($table->buildDownloadData()['rows'][10]['link_ha']['data']);
  }

  /**
   * Tests shared homepage rows, totals, map markers and map funding coverage.
   */
  #[DataProvider('requirementsProvider')]
  public function testHomepageOverviewAndMap(?float $adjusted, float $requirements, float $coverage): void {
    [, $overview] = $this->createPlanMetricsFixture($adjusted);
    $plans = $overview->getPlans();
    $this->assertCount(1, $plans);
    $this->assertSame((int) $requirements, $plans[10]->getRequirements());
    $this->assertSame($coverage, $plans[10]->getCoverage());
    $this->assertSame($requirements, $overview->getTotalRequirements());
    $this->assertSame(300000.0, $overview->getTotalFunding());
    $this->assertSame(800.0, (float) $overview->getCaseloadTotalValues(['in_need' => 'In Need'])['in_need']);

    $table = $this->createBlockPlugin('global_plan_table', [], [
      'year' => new Context(new ContextDefinition('string'), '2027'),
    ]);
    $this->setPrivateProperty($table, 'queryHandlers', ['plans_overview' => $overview]);
    $table_data = $table->buildTableData();
    $this->assertSame((int) $requirements, $table_data['rows'][10]['requirements']['data-raw-value']);
    $this->assertSame($coverage, $table_data['rows'][10]['coverage']['data-raw-value']);
    $this->assertSame(800, $table_data['rows'][10]['inneed']['data-raw-value']);
    $this->assertSame(400, $table_data['rows'][10]['targeted']['data-raw-value']);

    $map = $this->createBlockPlugin('global_plan_overview_map', [], [
      'year' => new Context(new ContextDefinition('string'), '2027'),
    ]);
    $this->setPrivateProperty($map, 'queryHandlers', [
      'plans_overview' => $overview,
      'country' => $this->createMock(CountryQuery::class),
    ]);
    $payload = $map->buildMapDataSettings('adjusted-plan-test');
    $this->assertNotEmpty($payload['map']['json']);
    foreach ($payload['map']['json'] as $tab) {
      $this->assertCount(1, $tab['locations']);
      $location = reset($tab['locations']);
      $this->assertSame((int) $requirements, $location['requirements']);
      $this->assertSame($coverage, $location['coverage']);
      $this->assertSame(800, $location['in_need']);
      $this->assertSame(400, $location['target']);
    }
    $this->assertContains('plan_id:10', $payload['cache_tags']);
  }

  /**
   * Provides adjusted requirements, a missing adjustment and a genuine zero.
   */
  public static function requirementsProvider(): array {
    return [
      'adjusted' => [600000.0, 600000.0, 50.0],
      'full fallback' => [NULL, 1000000.0, 30.0],
      'adjusted zero' => [0.0, 0.0, 0.0],
    ];
  }

  /**
   * Tests legacy funding gaps continue treating missing funding as zero.
   */
  #[DataProvider('fundingGapProvider')]
  public function testFundingGapUsesZeroForMissingFunding(string $source, ?float $funding, float $expected): void {
    [$contexts] = $this->createPlanMetricsFixture(600000.0, $funding, $source);
    $block = $this->createBlockPlugin('plan_headline_figures', [], $contexts);
    $item = $block->getItemTypePluginForColumn([
      'item_type' => 'funding_data',
      'config' => ['data_type' => 'funding_gap'],
    ], $block->getBlockContext());

    $this->assertSame($expected, $item->getValue());
    $render = $item->getRenderArray();
    $this->assertSame($expected, $render['content']['#value']);
    $this->assertContains('plan_id:10', $render['#cache']['tags']);
  }

  /**
   * Provides missing, zero and positive funding from both metric sources.
   */
  public static function fundingGapProvider(): array {
    return [
      'GHO missing funding' => [PlanEntity::DATA_SOURCE_GHO, NULL, 600000.0],
      'GHO zero funding' => [PlanEntity::DATA_SOURCE_GHO, 0.0, 600000.0],
      'GHO positive funding' => [PlanEntity::DATA_SOURCE_GHO, 300000.0, 300000.0],
      'Country Module missing funding' => [PlanEntity::DATA_SOURCE_PLAN, NULL, 2000000.0],
      'Country Module zero funding' => [PlanEntity::DATA_SOURCE_PLAN, 0.0, 2000000.0],
      'Country Module positive funding' => [PlanEntity::DATA_SOURCE_PLAN, 300000.0, 1700000.0],
    ];
  }

  /**
   * Creates plan consumers with controlled remote data and a real resolver.
   *
   * @param float|null $adjusted
   *   Adjusted GHO requirements, or NULL to provide only Full requirements.
   * @param float|null $funding
   *   Imported FTS funding, or NULL when funding is unavailable.
   * @param string $source
   *   The plan's configured metric source.
   *
   * @return array
   *   The plan section contexts and homepage overview query.
   */
  private function createPlanMetricsFixture(?float $adjusted, ?float $funding = 300000.0, string $source = PlanEntity::DATA_SOURCE_GHO): array {
    GhoYear::create(['year' => 2027, 'status' => TRUE])->save();
    $this->config('ghi_blocks.global_settings')->set('2027', [
      'requirements' => TRUE,
      'funding' => TRUE,
      'coverage' => TRUE,
      'prioritized_target' => TRUE,
      'prioritized_requirements' => TRUE,
    ])->save();
    $plan_fields = [
      'field_plan_data_source' => 'string',
      'field_short_name' => 'string',
      'field_requirements' => 'decimal',
      'field_funding_total' => 'decimal',
      'field_visible_on_global_pages' => 'boolean',
      'field_is_part_of_gho' => 'boolean',
    ];
    foreach ($plan_fields as $name => $type) {
      $this->createField('base_object', 'plan', $type, $name, $name);
    }
    foreach (['field_latitude', 'field_longitude'] as $name) {
      $this->createField('base_object', 'country', 'decimal', $name, $name);
    }
    $contexts = $this->getPlanSectionContexts([
      'field_original_id' => 10,
      'field_year' => 2027,
      'field_plan_data_source' => $source,
      'field_short_name' => 'Regional plan',
      // Imported requirements deliberately differ from both GHO scopes.
      'field_requirements' => 2000000,
      'field_funding_total' => $funding,
      'field_visible_on_global_pages' => TRUE,
      'field_is_part_of_gho' => TRUE,
    ]);
    $facts = [];
    $metric_values = [
      'In Need' => [1000, 800],
      'Target' => [500, 400],
      'Prioritized People Targeted' => [300, 250],
      'Requirements' => [1000000, $adjusted],
      'Prioritized Total Cost' => [400000, 300000],
    ];
    foreach ($metric_values as $metric => $values) {
      foreach ($values as $index => $value) {
        if ($value !== NULL) {
          $facts[] = new GhoFact((object) [
            'Id' => count($facts) + 1,
            'PlanId' => 10,
            'MetricTypeId' => 1,
            'ValueNum' => $value,
            'AsOfDate' => '2026-12-01',
            'metricType' => (object) ['Id' => 1, 'Name' => $metric],
            'revisionState' => (object) ['Id' => 3, 'Name' => 'GHO', 'ReferenceCode' => 'GHO'],
            'aggregationType' => (object) ['Id' => $index + 1, 'Name' => $index ? 'Adjusted' : 'Full'],
          ]);
        }
      }
    }
    // A Full-only partial breakdown must not replace the Full plan total when
    // adjusted requirements are absent. Adjusted totals, including zero, win.
    foreach ([1 => 400000, 2 => 300000] as $location_id => $value) {
      $facts[] = new GhoFact((object) [
        'Id' => count($facts) + 1,
        'PlanId' => 10,
        'LocationId' => $location_id,
        'MetricTypeId' => 1,
        'ValueNum' => $value,
        'AsOfDate' => '2026-12-01',
        'metricType' => (object) ['Id' => 1, 'Name' => 'Requirements'],
        'revisionState' => (object) ['Id' => 3, 'Name' => 'GHO', 'ReferenceCode' => 'GHO'],
        'aggregationType' => (object) ['Id' => 1, 'Name' => 'Full'],
      ]);
    }
    $gho_query = $this->createMock(GhoFactQuery::class);
    $gho_query->method('getFactsForPlans')->willReturn([10 => $facts]);
    $remote_plan = $this->createMock(Plan::class);
    $remote_plan->method('id')->willReturn(10);
    $remote_plan->method('getName')->willReturn('Regional plan');
    $remote_plan->method('getPlanType')->willReturn(new PlanType((object) [
      'Id' => 1,
      'Name' => $contexts['plan']->getContextValue()->getPlanType()->label(),
    ]));
    $remote_plan->method('isPartOfGho')->willReturn(TRUE);
    $plan_query = $this->createMock(PlanQuery::class);
    $plan_query->method('getPlansByYear')->willReturn([10 => $remote_plan]);
    $overview = new PlanOverviewQuery([], 'plan_overview', ['id' => 'plan_overview']);
    $manager = $this->createMock(FabricQueryManager::class);
    $manager->method('createInstance')->willReturnMap([
      ['attachment', [], $this->createMock(AttachmentQuery::class)],
      ['attachment_prototype', [], $this->createMock(AttachmentPrototypeQuery::class)],
      ['gho_fact', [], $gho_query],
      ['governing_entity', [], $this->createMock(GoverningEntityQuery::class)],
      ['plan', [], $plan_query],
      ['plan_overview', [], $overview],
      ['country', [], $this->createMock(CountryQuery::class)],
    ]);
    $resolver = new PlanMetricResolver($manager, $this->container->get('ghi_plans.publication'), $this->container->get('current_user'));
    $this->setPrivateProperty($overview, 'planQuery', $plan_query);
    $this->setPrivateProperty($overview, 'planMetricResolver', $resolver);
    $overview->setYear(2027);
    $endpoint_manager = $this->createMock(EndpointQueryManager::class);
    $endpoint_manager->method('createInstance')->willReturn($this->createMock(FlowSearchQuery::class));
    $this->container->set('plugin.manager.fabric_query_manager', $manager);
    $this->container->set('plugin.manager.endpoint_query_manager', $endpoint_manager);
    $this->container->set('ghi_plans.plan_metric_resolver', $resolver);
    return [$contexts, $overview];
  }

}
