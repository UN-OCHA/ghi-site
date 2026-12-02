<?php

namespace Drupal\Tests\ghi_plans\Kernel\Entities;

use Drupal\Core\Config\FileStorage;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ghi_plans\ApiObjects\Attachments\CaseloadAttachmentInterface;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\options\Plugin\Field\FieldType\ListStringItem;
use Drupal\Tests\ghi_base_objects\Kernel\BaseObjectKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests plan base objects.
 */
#[Group('ghi_plans')]
class PlanTest extends BaseObjectKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'options',
    'ghi_gho',
    'ghi_plans',
  ];

  /**
   * Tests caseload selection and plan-level metric sources.
   */
  public function testGetPlanCaseload() {
    $plan_type = $this->createBaseObjectType([
      'id' => 'plan',
      'field_plan_caseload' => ['type' => 'ghi_plans_plan_caseload', 'label' => 'Country Module plan caseload'],
      'field_plan_data_source' => ['type' => 'list_string', 'label' => 'Plan metric source'],
      'field_plan_prioritized_source' => ['type' => 'list_string', 'label' => 'Prioritized metric source'],
    ]);
    $plan = $this->createBaseObject([
      'type' => $plan_type->id(),
      'field_plan_caseload' => NULL,
    ]);
    $caseload_1 = $this->prophesize(CaseloadAttachmentInterface::class);
    $caseload_1->getFieldTypes()->willReturn(['inNeed', 'target']);
    $caseload_1->id()->willReturn(1);
    $caseload_2 = $this->prophesize(CaseloadAttachmentInterface::class);
    $caseload_2->getFieldTypes()->willReturn(['inNeed', 'target']);
    $caseload_2->id()->willReturn(2);
    $caseloads = [
      $caseload_1->reveal(),
      $caseload_2->reveal(),
    ];

    $this->assertNull($plan->getPlanCaseloadId());
    $this->assertEquals($caseload_1->reveal(), $plan->getPlanCaseload($caseloads));
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $plan->getPlanDataSource());
    $this->assertNull($plan->getPrioritizedDataSourceOverride());
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $plan->getEffectivePrioritizedDataSource());
    $this->assertFalse($plan->usesGhoData());
    $this->assertSame('auto', $plan->getGhoRevision());

    $plan = $this->createBaseObject([
      'type' => $plan_type->id(),
      'field_plan_caseload' => 2,
      'field_plan_data_source' => Plan::DATA_SOURCE_GHO,
      'field_plan_prioritized_source' => Plan::DATA_SOURCE_PLAN,
    ]);
    $this->assertEquals(2, $plan->getPlanCaseloadId());
    $this->assertEquals($caseload_2->reveal(), $plan->getPlanCaseload($caseloads));
    $this->assertSame(Plan::DATA_SOURCE_GHO, $plan->getPlanDataSource());
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $plan->getEffectivePrioritizedDataSource());
    $this->assertTrue($plan->usesGhoData());
  }

  /**
   * Tests exported revision settings, persistence and legacy defaults.
   */
  public function testGhoRevisionSelection(): void {
    $this->createBaseObjectType(['id' => 'plan']);
    $config = new FileStorage($this->root . '/../config');
    $storage = $config->read('field.storage.base_object.field_plan_gho_revision');
    $storage['settings'] = ListStringItem::storageSettingsFromConfigData($storage['settings']);
    FieldStorageConfig::create($storage)->save();
    FieldConfig::create($config->read('field.field.base_object.plan.field_plan_gho_revision'))->save();
    $plan = $this->createBaseObject(['type' => 'plan']);

    $this->assertSame('auto', $plan->getGhoRevision());
    $this->assertSame('auto', $plan->get('field_plan_gho_revision')->value);
    $this->assertSame(['auto', 'GHO', 'GHU', 'PLO', 'PLR'], array_keys(Plan::getGhoRevisionOptions()));
    foreach (['PLO', 'PLR', 'GHU', 'auto', 'GHO'] as $revision) {
      $plan->set('field_plan_gho_revision', $revision);
      $this->assertCount(0, $plan->get('field_plan_gho_revision')->validate());
      $plan->save();
      $plan = $this->container->get('entity_type.manager')->getStorage('base_object')->loadUnchanged($plan->id());
      $this->assertSame($revision, $plan->getGhoRevision());
    }
    $plan->set('field_plan_gho_revision', NULL);
    $this->assertSame('auto', $plan->getGhoRevision());
    $plan->set('field_plan_gho_revision', '');
    $this->assertSame('auto', $plan->getGhoRevision());
    $plan->set('field_plan_gho_revision', 'unsupported');
    $this->assertSame('auto', $plan->getGhoRevision());
    $this->assertCount(1, $plan->get('field_plan_gho_revision')->validate());
  }

}
