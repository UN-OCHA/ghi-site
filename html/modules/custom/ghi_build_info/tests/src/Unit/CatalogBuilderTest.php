<?php

namespace Drupal\Tests\ghi_build_info\Unit;

use Drupal\ghi_build_info\ActivityInfo\SnapshotCompiler;
use Drupal\ghi_build_info\CatalogBuilder;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests a small HA projection that retains separate source evidence.
 */
#[Group('ghi_build_info')]
class CatalogBuilderTest extends UnitTestCase {

  /**
   * Tests source model selections, bindings and diagnostics are debug-only.
   */
  public function testSourceDetailsAreSeparate(): void {
    $catalog = (new SnapshotCompiler())->compile($this->createModule(), '2026-12-16T12:00:00Z');
    $public = $catalog->toArray();
    $definition = $public['definitions'][0];
    foreach (['context', 'period_sets', 'dimensions', 'diagnostics'] as $name) {
      $this->assertArrayNotHasKey($name, $definition);
    }
    foreach ($definition['fields'] as $field) {
      $this->assertArrayNotHasKey('sources', $field);
      $this->assertArrayNotHasKey('aliases', $field);
    }
    $this->assertStringNotContainsString('AMOUNT_INN', json_encode($public, JSON_THROW_ON_ERROR));
    $this->assertArrayNotHasKey('diagnostics', $public);
    $debug = $catalog->getDebugInfo();
    $this->assertSame('MODEL', $debug['source_catalog']['definitions'][0]['context']['metric_model']);
    $this->assertArrayHasKey('tables', $debug['source_snapshot']);
    $this->assertArrayNotHasKey('source_snapshot', $catalog->getDebugInfo($definition['id']));
  }

  /**
   * Tests calendar choices preserve field sets and applicability.
   */
  public function testCalendarsAreContextual(): void {
    $module = $this->createModule();
    $alternate = $module['tables']['periodModels']['rows'][0];
    $alternate['id'] = 'alternate-period-model';
    $alternate['REFCODE'] = 'ALT';
    $alternate['references']['G1_PGROUPS'] = [['formId' => 'groups', 'recordId' => 'group-moment']];
    $module['tables']['periodModels']['rows'][] = $alternate;
    $attachment = $module['tables']['caseloads']['rows'][0];
    $attachment['id'] = 'another-attachment';
    $attachment['PM._id'] = $alternate['id'];
    $module['tables']['caseloads']['rows'][] = $attachment;
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $this->assertCount(1, $catalog->getDefinitions());
    $this->assertCount(2, $catalog->getContexts());
    $monitoring_calendars = [];
    foreach ($catalog->getContexts() as $id => $context) {
      $this->assertCount(1, $context['attachment_ids']);
      $this->assertSame([], $catalog->getCalendars($id, 'planning.in_need'));
      $needs = $catalog->getCalendars($id, 'needs.in_need');
      $this->assertSame('month_end', reset($needs)['frequency']);
      $monitoring = $catalog->getCalendars($id, 'monitoring.periodical_reach');
      $monitoring_calendars[] = reset($monitoring)['frequency'];
    }
    $this->assertEqualsCanonicalizing(['monthly', 'month_end'], $monitoring_calendars);
  }

  /**
   * Tests identical source calendars are stored once across data forms.
   */
  public function testCalendarReuseAndMultipleSchedules(): void {
    $module = $this->createModule();
    $module['tables']['periodModels']['rows'][0]['references']['G1_DFORMS'][] = ['recordId' => 'df-needs'];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $contexts = $catalog->getContexts();
    $context = reset($contexts);
    $this->assertCount(2, $catalog->toArray()['calendars']);
    $this->assertCount(2, $catalog->getCalendars($context['id'], 'needs.in_need'));
    $this->assertCount(1, $catalog->getCalendars($context['id'], 'monitoring.cumulative_reach'));
  }

  /**
   * Tests renamed source model records cannot change an identical field set ID.
   */
  public function testSourceModelIdentityDoesNotDefineFields(): void {
    $module = $this->createModule();
    $original = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $module['tables']['metricModels']['rows'][0]['id'] = 'copied-model';
    $module['tables']['metricModels']['rows'][0]['REFCODE'] = 'RENAMED';
    $module['tables']['caseloads']['rows'][0]['MM._id'] = 'copied-model';
    $copy = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $this->assertSame(array_keys($original->getDefinitions()), array_keys($copy->getDefinitions()));
    $this->assertNotSame($original->getDebugInfo()['source_catalog']['definitions'][0]['id'], $copy->getDebugInfo()['source_catalog']['definitions'][0]['id']);
  }

  /**
   * Tests units and scope are meaningful differences, unlike source model IDs.
   */
  public function testMeaningfulDifferencesStaySeparate(): void {
    $catalog = (new SnapshotCompiler())->compile($this->createModule(), '2026-12-16T12:00:00Z');
    $source = $catalog->getDebugInfo()['source_catalog'];
    $copy = $source['definitions'][0];
    $copy['id'] = 'different-unit';
    $copy['fields'][0]['unit'] = ['mode' => 'fixed', 'label' => 'Households'];
    $source['definitions'][] = $copy;
    $copy['id'] = 'different-scope';
    $copy['fields'][0]['scope'] = 'partner';
    $source['definitions'][] = $copy;
    $this->assertCount(3, (new CatalogBuilder())->build($source)->getDefinitions());
  }

  /**
   * Tests equivalent figures cannot merge different physical read contexts.
   */
  public function testReadBindingsStaySeparate(): void {
    $catalog = (new SnapshotCompiler())->compile($this->createModule(), '2026-12-16T12:00:00Z');
    $source = $catalog->getDebugInfo()['source_catalog'];
    $copy = $source['definitions'][0];
    $copy['id'] = 'another-source-profile';
    $copy['context']['attachment_ids'] = ['another-attachment'];
    $copy['fields'][0]['sources'][0]['form_id'] = 'another-physical-form';
    $source['definitions'][] = $copy;
    $projected = (new CatalogBuilder())->build($source);
    $this->assertCount(1, $projected->getDefinitions());
    $this->assertCount(2, $projected->getContexts());
    $this->assertCount(2, $projected->getDebugInfo()['source_catalog']['definitions']);
  }

  /**
   * Tests unknown calendars and breakdowns are not asserted to be empty.
   */
  public function testUnassignedCapabilitiesRemainUnknown(): void {
    $module = $this->createModule();
    $module['tables']['caseloads']['rows'] = [];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $contexts = $catalog->getContexts();
    $context = reset($contexts);
    $this->assertFalse($context['assigned']);
    $this->assertNull($context['breakdowns']);
    $this->assertNull($context['field_calendars']['needs.in_need']);
    $this->assertSame([], $context['field_calendars']['planning.in_need']);
    $this->assertCount(1, $catalog->getDefinitions());
  }

  /**
   * Tests equal labels cannot collapse different component grains.
   */
  public function testBreakdownsDoNotMergeByLabel(): void {
    $catalog = (new SnapshotCompiler())->compile($this->createModule(), '2026-12-16T12:00:00Z');
    $source = $catalog->getDebugInfo()['source_catalog'];
    $copy = $source['definitions'][0]['dimensions'][0];
    $copy['reference_code'] = 'OTHER';
    $copy['components'] = 'OTHER';
    $source['definitions'][0]['dimensions'][] = $copy;
    $contexts = (new CatalogBuilder())->build($source)->getContexts();
    $this->assertCount(2, reset($contexts)['breakdowns']);
  }

  /**
   * Creates synthetic structural metadata with no operational values.
   */
  private function createModule(): array {
    return json_decode(file_get_contents(__DIR__ . '/../../fixtures/activityinfo-source.json'), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
