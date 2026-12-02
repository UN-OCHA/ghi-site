<?php

namespace Drupal\Tests\ghi_blocks\Kernel;

use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_plans\GhoYearPreviewBuilder;
use Drupal\ghi_plans\GhoYearPreview;
use Drupal\ghi_plans\PlanMetricResolver;
use Drupal\ghi_plans\ValueObject\PlanMetricValues;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests source inventory and a publication preview with adjusted totals.
 */
#[Group('ghi_plans')]
class GhoYearPreviewTest extends PlanBlockKernelTestBase {

  /**
   * Tests view-specific rows, summaries and totals without publishing the year.
   */
  public function testPreview(): void {
    $this->createField('base_object', 'plan', 'boolean', 'field_visible_on_global_pages', 'Global visibility');
    $this->createField('base_object', 'plan', 'boolean', 'field_is_part_of_gho', 'GHO inclusion');
    $this->createField('base_object', 'plan', 'string', 'field_plan_data_source', 'Metric source');
    $this->createPlanBaseObject([
      'name' => 'First plan',
      'field_year' => 2027,
      'field_original_id' => 10,
      'field_plan_data_source' => 'gho',
      'field_is_part_of_gho' => TRUE,
      'field_visible_on_global_pages' => TRUE,
    ]);
    $this->createPlanBaseObject([
      'name' => 'Second plan',
      'field_year' => 2027,
      'field_original_id' => 11,
      'field_plan_data_source' => 'gho',
      'field_is_part_of_gho' => TRUE,
      'field_visible_on_global_pages' => FALSE,
    ]);
    $full = [
      10 => new PlanMetricValues('gho', ['in_need' => 0, 'target' => 100, 'requirements' => 125]),
      11 => new PlanMetricValues('gho'),
    ];
    $aggregate = [
      10 => new PlanMetricValues('gho', ['in_need' => 0, 'target' => 80, 'requirements' => 100]),
      11 => new PlanMetricValues('gho', ['in_need' => 999, 'requirements' => 999]),
    ];
    $resolver = $this->createMock(PlanMetricResolver::class);
    $resolver->method('resolveForPreview')->willReturnCallback(fn (array $plans, ?string $source = NULL, bool $for_aggregation = FALSE): array => $for_aggregation ? $aggregate : $full);
    $preview = new GhoYearPreview($this->container->get('entity_type.manager'), $resolver, $this->container->get('ghi_plans.publication'));
    $builder = new GhoYearPreviewBuilder($preview, $this->container->get('string_translation'));
    $year = GhoYear::create(['year' => 2027]);
    $year->save();
    $revision = $year->getRevisionId();

    $build = $builder->build($year);
    $this->assertSame(0, $build['#cache']['max-age']);
    $this->assertArrayNotHasKey('filters', $build);
    $this->assertCount(2, $build['data']['#props']['rows']);
    $this->assertSame('2', $build['summary'][0]['count']['#value']);
    $this->assertSame('1', $build['summary'][1]['count']['#value']);
    $this->assertSame('1', $build['summary'][2]['count']['#value']);
    $this->assertSame('0', $build['data']['#props']['rows'][0]['in_need']);
    $this->assertSame('—', $build['data']['#props']['rows'][0]['prioritized_target']);
    $this->assertArrayNotHasKey('funding', $build['data']['#props']['columns']);
    $this->assertArrayNotHasKey('totals', $build);

    $build = $builder->build($year, 'publication');
    $this->assertCount(1, $build['data']['#props']['rows']);
    $this->assertSame('1', $build['summary'][0]['count']['#value']);
    $this->assertSame('1', $build['summary'][1]['count']['#value']);
    $this->assertSame('100', $build['data']['#props']['rows'][0]['target']);
    $this->assertArrayNotHasKey('figures', $build);
    $this->assertCount(1, $build['excluded']['table']['#props']['rows']);
    $this->assertCount(count($build['data']['#props']['columns']), $build['data']['#props']['rows'][0]);
    $build = $builder->build($year, 'publication', 'figures');
    $this->assertArrayNotHasKey('data', $build);
    $this->assertArrayNotHasKey('summary', $build);
    $this->assertSame('80', $build['figures']['target']['value']['#value']);
    $this->assertSame('100', $build['figures']['requirements']['value']['#value']);
    $this->assertSame('0', $build['figures']['in_need']['value']['#value']);
    $this->assertSame('1', $build['figures']['plans']['value']['#value']);
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->assertEquals($revision, GhoYear::load(2027)->getRevisionId());
  }

}
