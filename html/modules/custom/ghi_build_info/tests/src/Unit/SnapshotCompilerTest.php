<?php

namespace Drupal\Tests\ghi_build_info\Unit;

use Drupal\ghi_build_info\ActivityInfo\SnapshotCompiler;
use Drupal\ghi_build_info\Definition\BuildInfoCatalog;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests source model synthesis with synthetic, non-operational metadata.
 */
#[Group('ghi_build_info')]
class SnapshotCompilerTest extends UnitTestCase {

  /**
   * Tests source phases, scoped field IDs and moment schedules.
   */
  public function testV2PhasesAndSchedules(): void {
    $catalog = (new SnapshotCompiler())->compile($this->createModule(), '2026-12-16T12:00:00Z');
    $this->assertTrue($catalog->toArray()['inspection_only']);
    $this->assertCount(1, $catalog->getDefinitions());
    $definitions = $catalog->getDefinitions();
    $definition = reset($definitions);
    $this->assertSame('planning', $definition->resolveField('planning.in_need')['phase']);
    $this->assertSame('needs', $definition->resolveField('needs.in_need')['phase']);
    $this->assertSame('cumulative', $definition->resolveField('monitoring.cumulative_reach')['temporal_kind']);
    $this->assertNull($definition->resolveField('in_need'));
    $raw = $this->getDebugProfile($catalog);
    $fields = array_column($raw['fields'], NULL, 'key');
    $this->assertCount(2, $fields['planning.in_need']['sources']);
    $sets = array_column($raw['period_sets'], NULL, 'data_form');
    $this->assertSame('M', $sets['6.2']['group']);
    $this->assertSame('EM', $sets['7.2A']['group']);
    $this->assertSame('as_of', $sets['7.2A']['periods'][0]['kind']);
    $this->assertNull($sets['7.2A']['periods'][0]['start']);
  }

  /**
   * Tests that V1 uses typed metric references instead of absent V2 code lists.
   */
  public function testV1TypedMembership(): void {
    $module = $this->createModule();
    unset($module['tables']['metricModels']['rows'][0]['METRIC_CCODES_CALCRLV']);
    $module['tables']['metricModels']['rows'][0]['references'] = ['METRICS_MAN' => [['recordId' => 'metric-plan']]];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $definitions = $catalog->getDefinitions();
    $definition = reset($definitions);
    $this->assertSame(['planning.in_need' => 'People in Need'], $definition->getFieldOptions());
  }

  /**
   * Tests that an explicitly empty V2 membership cannot fall back to V1 refs.
   */
  public function testEmptyV2Membership(): void {
    $module = $this->createModule();
    $module['tables']['metricModels']['rows'][0]['METRIC_CCODES_CALCRLV'] = '||';
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $definitions = $catalog->getDefinitions();
    $this->assertSame([], reset($definitions)->getFields());
  }

  /**
   * Tests that selected DM/PM variants share fields, not attachment contexts.
   */
  public function testDifferentSelectedModels(): void {
    $module = $this->createModule();
    $module['tables']['caseloads']['rows'][] = [
      'id' => 'attachment-two',
      'ATYPE._id' => 'atype',
      'MM._id' => 'mm',
      'DM._id' => NULL,
      'PM._id' => 'pm',
    ];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $this->assertCount(1, $catalog->getDefinitions());
    $this->assertCount(2, $catalog->getContexts());
    foreach ($catalog->getContexts() as $context) {
      $this->assertCount(1, $context['attachment_ids']);
    }
  }

  /**
   * Tests that unused models do not receive invented DM/PM assignments.
   */
  public function testUnassignedModelPreview(): void {
    $module = $this->createModule();
    $module['tables']['caseloads']['rows'] = [];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $data = $this->getDebugProfile($catalog);
    $this->assertFalse($data['context']['assigned']);
    $this->assertSame([], $data['period_sets']);
    $this->assertSame([], $data['dimensions']);
    $this->assertContains('unassigned_model_preview', array_column($data['diagnostics'], 'code'));
  }

  /**
   * Tests that missing final fields are diagnosed, never aliased by label.
   */
  public function testMissingPhysicalField(): void {
    $module = $this->createModule();
    $module['dataSchemas']['7.2A']['fields'] = [];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $definitions = $catalog->getDefinitions();
    $definition = reset($definitions);
    $this->assertFalse($definition->resolveField('needs.in_need')['available']);
    $this->assertArrayNotHasKey('needs.in_need', $definition->getFieldOptions());
    $this->assertContains('missing_physical_metric', array_column($this->getDebugProfile($catalog)['diagnostics'], 'code'));
  }

  /**
   * Tests the known combined-dimension mismatch without a silent alias.
   */
  public function testDimensionMismatch(): void {
    $module = $this->createModule();
    $module['dataSchemas']['3.2A']['fields'][] = ['id' => 'old-dimension', 'code' => 'DISAG_AGE_SEX'];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $data = $this->getDebugProfile($catalog);
    $this->assertFalse($data['dimensions'][0]['available']);
    $this->assertContains('missing_physical_dimension', array_column($data['diagnostics'], 'code'));
    $this->assertContains('configured_dimension_missing', array_column($catalog->getDebugInfo()['source_catalog']['diagnostics'], 'code'));
  }

  /**
   * Tests that empty V2 dimension membership cannot reactivate V1 references.
   */
  public function testEmptyV2DimensionMembership(): void {
    $module = $this->createModule();
    $model = &$module['tables']['disaggregationModels']['rows'][0];
    $model['DISAG_CCODES_RLV'] = '||';
    $model['USE'] = 'All';
    $model['references']['RFORMS_OPT'] = [['recordId' => 'rf']];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $this->assertSame([], $this->getDebugProfile($catalog)['dimensions']);
  }

  /**
   * Tests V1 grouped periods and explicit period subsets without V2 fields.
   */
  public function testV1PeriodModels(): void {
    $module = $this->createModule();
    $module['tables']['periodModels']['rows'][0] = [
      'id' => 'pm',
      'REFCODE' => 'V1',
      'USEPGROUP' => 'Grouped',
      'USELP' => 'Same',
      'references' => [
        'PGROUPS_LC' => [['formId' => 'groups', 'recordId' => 'group-month']],
      ],
    ];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $sets = array_column($this->getDebugProfile($catalog)['period_sets'], NULL, 'data_form');
    $this->assertSame('period-month', $sets['6.2']['periods'][0]['id']);

    $module['tables']['periodModels']['rows'][0]['USEPGROUP'] = 'Custom';
    $module['tables']['periodModels']['rows'][0]['references'] = [
      'PERIODS_LC' => [['recordId' => 'period-moment']],
    ];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $sets = array_column($this->getDebugProfile($catalog)['period_sets'], NULL, 'data_form');
    $this->assertSame('period-moment', $sets['6.2']['periods'][0]['id']);
    $this->assertCount(1, $sets['6.2']['periods']);
  }

  /**
   * Tests V1 LP-only forms and their separate partner reporting schedule.
   */
  public function testV1PartnerScope(): void {
    $module = $this->createModule();
    $module['tables']['dataForms']['rows'][1]['USERLEVEL.REFCODE'] = 'LP';
    $module['tables']['periodModels']['rows'][0] = [
      'id' => 'pm',
      'REFCODE' => 'V1',
      'USEPGROUP' => 'Grouped',
      'USELP' => 'Different',
      'references' => [
        'PGROUPS_LC' => [['formId' => 'groups', 'recordId' => 'group-month']],
        'PGROUPS_LP' => [['formId' => 'groups', 'recordId' => 'group-moment']],
      ],
    ];
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $definitions = $catalog->getDefinitions();
    $definition = reset($definitions);
    $this->assertSame('partner', $definition->resolveField('partner.monitoring.cumulative_reach')['scope']);
    $this->assertNull($definition->resolveField('monitoring.cumulative_reach'));
    $sets = array_column($this->getDebugProfile($catalog)['period_sets'], NULL, 'data_form');
    $this->assertSame('EM', $sets['6.2']['group']);
    $this->assertSame('M', $sets['7.2A']['group']);
  }

  /**
   * Tests V2 project forms even when both user levels can enter data.
   */
  public function testV2PartnerScope(): void {
    $module = $this->createModule();
    $module['tables']['dataForms']['rows'][1]['USERLEVEL.REFCODE'] = 'LC|LP';
    $module['tables']['dataForms']['rows'][1]['EFORM_LP.REFCODE'] = 'PRJ';
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $definitions = $catalog->getDefinitions();
    $this->assertSame('partner', reset($definitions)->resolveField('partner.monitoring.cumulative_reach')['scope']);
  }

  /**
   * Tests that unknown period types remain explicit instead of being inferred.
   */
  public function testUnknownPeriodKind(): void {
    $module = $this->createModule();
    $module['tables']['periods']['rows'][0]['GLOBPERIOD.GLOBPGROUP.PERIODTYPE'] = 'New type';
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $data = $this->getDebugProfile($catalog);
    $this->assertSame('unknown', $data['period_sets'][0]['periods'][0]['kind']);
    $this->assertContains('unknown_period_kind', array_column($data['diagnostics'], 'code'));
  }

  /**
   * Tests that empty groups remain empty instead of becoming monthly periods.
   */
  public function testEmptySchedule(): void {
    $module = $this->createModule();
    $module['referenceCodes']['groups'][0]['code'] = 'Y';
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $data = $this->getDebugProfile($catalog);
    $sets = array_column($data['period_sets'], NULL, 'data_form');
    $this->assertSame([], $sets['6.2']['periods']);
    $this->assertContains('empty_period_set', array_column($data['diagnostics'], 'code'));
  }

  /**
   * Tests rejecting ambiguous source record identities.
   */
  public function testDuplicateSourceRecord(): void {
    $module = $this->createModule();
    $module['tables']['metrics']['rows'][] = $module['tables']['metrics']['rows'][0];
    $this->expectException(\InvalidArgumentException::class);
    (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
  }

  /**
   * Creates a small source-only module with no real records or credentials.
   */
  public function createModule(): array {
    return json_decode(file_get_contents(__DIR__ . '/../../fixtures/activityinfo-source.json'), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Returns source evidence without depending on the HA-facing field set shape.
   */
  private function getDebugProfile(BuildInfoCatalog $catalog): array {
    return $catalog->getDebugInfo()['source_catalog']['definitions'][0];
  }

}
