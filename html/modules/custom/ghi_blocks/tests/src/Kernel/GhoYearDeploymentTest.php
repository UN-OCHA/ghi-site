<?php

namespace Drupal\Tests\ghi_blocks\Kernel;

use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests rollout preserves recorded publication decisions when rerun.
 */
#[Group('ghi_plans')]
class GhoYearDeploymentTest extends PlanBlockKernelTestBase {

  /**
   * Tests initial statuses and preserves decisions on repeated deployment.
   */
  public function testDeploymentPreservesPublicationDecisions(): void {
    foreach ([2024, 2025, 2026, 2027, 2028] as $year) {
      $this->createHomepage($year);
    }
    $this->createPlanBaseObject(['field_year' => 2000]);
    $this->createPlanBaseObject(['field_year' => 2026]);
    $this->createPlanBaseObject(['field_year' => 2027]);
    $published = GhoYear::create(['year' => 2028]);
    $published->setPublished();
    $published->setRevisionLogMessage('Approved before deployment.');
    $published->save();
    $revision = $published->getRevisionId();
    $draft = GhoYear::create(['year' => 2024]);
    $draft->setRevisionLogMessage('Explicitly withheld before deployment.');
    $draft->save();
    $draft_revision = $draft->getRevisionId();
    $role = Role::create(['id' => 'administrator', 'label' => 'Administrator']);
    $role->save();
    // The removed key has no current schema; seed the legacy configuration as
    // it would exist before the new code was deployed.
    $this->container->get('config.storage')->write('ghi_blocks.block_settings', ['caseload_trends_include_unreleased_gho' => TRUE]);
    $this->container->get('module_handler')->loadInclude('ghi_plans', 'install');

    for ($run = 0; $run < 2; $run++) {
      \ghi_plans_update_10003();
      $storage = $this->container->get('entity_type.manager')->getStorage('gho_year');
      $storage->resetCache();
      $this->assertTrue(GhoYear::load(2028)->isPublished());
      $this->assertEquals($revision, GhoYear::load(2028)->getRevisionId());
      $this->assertFalse(GhoYear::load(2024)->isPublished());
      $this->assertEquals($draft_revision, GhoYear::load(2024)->getRevisionId());
      $this->assertTrue(GhoYear::load(2025)->isPublished());
      $this->assertTrue(GhoYear::load(2026)->isPublished());
      $this->assertSame('Initialized as Published during deployment.', GhoYear::load(2026)->getRevisionLogMessage());
      $this->assertFalse(GhoYear::load(2027)->isPublished());
      $this->assertSame('Initialized as Draft during deployment.', GhoYear::load(2027)->getRevisionLogMessage());
      $this->assertCount(5, $storage->loadByProperties());
      $this->assertNull(GhoYear::load(2000));
      $this->assertTrue(Role::load('administrator')->hasPermission('manage gho publication'));
      $this->assertNull($this->config('ghi_blocks.block_settings')->get('caseload_trends_include_unreleased_gho'));
    }
  }

  /**
   * Tests that imported history cannot expand the GHO administration range.
   */
  public function testCreationBeforeFirstHomepageIsRejected(): void {
    $this->createHomepage(2018);
    $this->createHomepage(2027);
    $this->assertSame(2018, $this->container->get('ghi_gho.year_range')->getMinimumYear());
    $this->expectException(EntityStorageException::class);
    GhoYear::create(['year' => 2017])->save();
  }

  /**
   * Creates a real homepage container, independently of its publication state.
   */
  private function createHomepage(int $year): Node {
    if (!NodeType::load('homepage')) {
      NodeType::create(['type' => 'homepage', 'name' => 'Homepage'])->save();
    }
    if (!FieldConfig::loadByName('node', 'homepage', 'field_year')) {
      $this->createField('node', 'homepage', 'integer', 'field_year', 'Year');
    }
    $homepage = Node::create([
      'type' => 'homepage',
      'title' => 'Homepage ' . $year,
      'field_year' => $year,
      'status' => FALSE,
    ]);
    $homepage->save();
    return $homepage;
  }

}
