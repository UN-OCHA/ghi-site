<?php

namespace Drupal\Tests\ghi_plans\Unit;

use Drupal\ghi_plans\ApiObjects\Facts\GhoFact;
use Drupal\hpc_api\ApiObjects\Types\AggregationType;
use Drupal\hpc_api\ApiObjects\Types\RevisionState;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the GHO fact API object.
 */
#[Group('ghi_plans')]
class GhoFactTest extends UnitTestCase {

  /**
   * Tests fact values and dimensional references.
   */
  public function testFact(): void {
    $fact = new GhoFact((object) [
      'Id' => 1,
      'PlanId' => 10,
      'PeriodId' => 20,
      'LocationId' => 30,
      'SectorId' => 40,
      'MetricTypeId' => 50,
      'AggregationTypeId' => 2,
      'RevisionStateId' => GhoFact::GHO_REVISION_STATE_ID,
      'revisionState' => (object) [
        'Id' => 3,
        'Name' => 'GHO Original',
        'ReferenceCode' => 'GHO',
      ],
      'AsOfDate' => '2026-10-01',
      'ValueNum' => 125000,
      'Description' => 'Current GHO value',
      'metricType' => (object) [
        'Id' => 50,
        'Name' => 'People in need',
        'HPCType' => 'inNeed',
      ],
      'aggregationType' => (object) [
        'Id' => 2,
        'Name' => 'Full',
      ],
      'sector' => (object) [
        'Id' => 40,
        'Name' => 'Health',
        'EntityTypeId' => 60,
        'ReferenceCode' => 'HEA',
      ],
    ]);

    $this->assertSame(10, $fact->getPlanId());
    $this->assertSame(20, $fact->getPeriodId());
    $this->assertSame(30, $fact->getLocationId());
    $this->assertSame(40, $fact->getSectorId());
    $this->assertSame('in_need', $fact->getMetricName());
    $this->assertSame(2, $fact->getAggregationTypeId());
    $this->assertInstanceOf(AggregationType::class, $fact->getAggregationType());
    $this->assertTrue($fact->isFullAggregation());
    $this->assertFalse($fact->isAdjustedAggregation());
    $this->assertTrue($fact->isGhoRevision());
    $this->assertSame('GHO', $fact->getRevisionState()->getReferenceCode());
    $this->assertSame(125000.0, $fact->getValue());
    $this->assertSame('Health', $fact->getSectorName());
    $this->assertSame(60, $fact->getSectorEntityTypeId());
    $this->assertSame('HEA', $fact->getSectorReferenceCode());
  }

  /**
   * Tests hydration of the stable code across the PlanRevised rename.
   */
  #[DataProvider('revisedNameProvider')]
  public function testRenamedRevision(string $name): void {
    $fact = new GhoFact((object) [
      'Id' => 1,
      'PlanId' => 10,
      'MetricTypeId' => 5,
      'RevisionStateId' => 2,
      'ValueNum' => 100,
      'revisionState' => (object) ['Id' => 2, 'Name' => $name, 'ReferenceCode' => 'PLR'],
    ]);

    $this->assertInstanceOf(RevisionState::class, $fact->getRevisionState());
    $this->assertSame('PLR', $fact->getRevisionState()->getReferenceCode());
    $this->assertSame('current', $fact->getRevisionState()->getMachineName());
    $this->assertFalse($fact->isGhoRevision());
  }

  /**
   * Provides the old and new names for the same revision.
   */
  public static function revisedNameProvider(): array {
    return [['Current'], ['PlanRevised']];
  }

}
