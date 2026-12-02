<?php

namespace Drupal\Tests\ghi_plans\Unit;

use Drupal\ghi_plans\ApiObjects\Attachments\CaseloadAttachmentInterface;
use Drupal\ghi_plans\ApiObjects\Facts\GhoFact;
use Drupal\ghi_plans\ApiObjects\PlanEntityInterface;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\PlanMetricResolver;
use Drupal\ghi_plans\PlanPublication;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentPrototypeQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\AttachmentQuery;
use Drupal\ghi_plans\Plugin\FabricQuery\GhoFactQuery;
use Drupal\hpc_api\ApiObjects\Types\RevisionState;
use Drupal\hpc_api\Query\FabricQueryManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tests source-aware plan metric resolution.
 */
#[Group('ghi_plans')]
class PlanMetricResolverTest extends UnitTestCase {

  /**
   * Tests preview cannot contaminate ordinary resolution on the same service.
   */
  #[DataProvider('previewRevisionProvider')]
  public function testDraftDataOnlyAvailableInAuthorizedPreview(string $revision): void {
    $attachments = $this->createMock(AttachmentQuery::class);
    $attachments->expects($this->never())->method('getAttachmentsByObject');
    $prototypes = $this->createMock(AttachmentPrototypeQuery::class);
    $facts = $this->createMock(GhoFactQuery::class);
    $facts->expects($this->once())->method('getFactsForPlans')->willReturn([
      10 => [$this->mockFact('target', 0, '2026-12-01', revision: $revision === Plan::GHO_REVISION_AUTO ? 'PLR' : $revision)],
    ]);
    $publication = $this->createMock(PlanPublication::class);
    $publication->method('isAllowed')->willReturn(FALSE);
    $resolver = $this->createResolver($attachments, $prototypes, $facts, $publication, TRUE);
    $plan = $this->mockPlanWithGhoRevision($revision);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getEffectivePrioritizedDataSource')->willReturn(Plan::DATA_SOURCE_GHO);

    $this->assertSame([], $resolver->resolve([10 => $plan]));
    $this->assertSame([], $resolver->resolveForAggregation([10 => $plan]));
    $this->assertSame([], $resolver->resolve([10 => $plan], Plan::DATA_SOURCE_GHO, $revision));
    $this->assertSame([], $resolver->resolveForAggregation([10 => $plan], Plan::DATA_SOURCE_GHO, $revision));
    $preview = $resolver->resolveForPreview([10 => $plan]);
    $this->assertSame(0.0, $preview[10]->get('target'));
    $this->assertSame('2026-12-01', $preview[10]->getSourceAsOfDate());
    $this->assertSame([], $resolver->resolve([10 => $plan]));
  }

  /**
   * Provides saved revisions that must remain subject to GHO publication.
   */
  public static function previewRevisionProvider(): array {
    return [['GHO'], ['PLR'], [Plan::GHO_REVISION_AUTO]];
  }

  /**
   * Tests source inventory stays Full while publication uses public figures.
   */
  #[DataProvider('previewAggregationProvider')]
  public function testPreviewInventoryAndPublicValues(?float $adjusted, float $expected): void {
    $attachments = $this->createMock(AttachmentQuery::class);
    $attachments->expects($this->never())->method('getAttachmentsByObject');
    $prototypes = $this->createMock(AttachmentPrototypeQuery::class);
    $facts = [$this->mockFact('requirements', 100, '2026-12-01', revision: 'PLR')];
    if ($adjusted !== NULL) {
      $facts[] = $this->mockFact('requirements', $adjusted, '2026-12-01', adjusted: TRUE, revision: 'PLR');
    }
    $query = $this->createMock(GhoFactQuery::class);
    $query->expects($this->exactly(2))->method('getFactsForPlans')->willReturn([10 => $facts]);
    $publication = $this->createMock(PlanPublication::class);
    $publication->method('isAllowed')->willReturn(FALSE);
    $resolver = $this->createResolver($attachments, $prototypes, $query, $publication, TRUE);
    $plan = $this->mockPlanWithGhoRevision('PLR');
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getEffectivePrioritizedDataSource')->willReturn(Plan::DATA_SOURCE_GHO);

    $this->assertSame(100.0, $resolver->resolveForPreview([10 => $plan])[10]->get('requirements'));
    $this->assertSame($expected, $resolver->resolveForPreview([10 => $plan], for_aggregation: TRUE)[10]->get('requirements'));
    $this->assertSame([], $resolver->resolve([10 => $plan]));
  }

  /**
   * Provides adjusted values, a genuine zero and a missing adjustment.
   */
  public static function previewAggregationProvider(): array {
    return [[80.0, 80.0], [0.0, 0.0], [NULL, 100.0]];
  }

  /**
   * Tests preview access is checked even when called outside its form route.
   */
  public function testPreviewRequiresPublicationPermission(): void {
    $resolver = $this->createResolver($this->createMock(AttachmentQuery::class), $this->createMock(AttachmentPrototypeQuery::class), $this->createMock(GhoFactQuery::class));
    $this->expectException(AccessDeniedHttpException::class);
    $resolver->resolveForPreview([]);
  }

  /**
   * Tests Country Module caseload and imported financial data.
   */
  #[DataProvider('countryModuleRevisionProvider')]
  public function testResolvePlanData(string $revision): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $gho_query->expects($this->never())->method('getFactsForPlans');
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $caseload = $this->createMock(CaseloadAttachmentInterface::class);
    $caseload->method('getPlanId')->willReturn(10);
    $caseload->method('id')->willReturn(100);
    $caseload->method('getValueCacheTags')->willReturn(['attachment_id:100', 'plan_id:10']);
    $caseload->method('getCaseloadValue')->willReturnMap([
      ['total_population', 'Population', 1000],
      ['in_need', NULL, 500],
      ['target', NULL, 300],
      ['expected_reach', 'Expected Reach', 250],
      ['latest_reach', NULL, 200],
    ]);
    $attachment_query->expects($this->once())
      ->method('getAttachmentsByObject')
      ->with(PlanEntityInterface::ENTITY_TYPE_PLAN, [10], 'caseload')
      ->willReturn([$caseload]);

    $plan = $this->mockPlanWithGhoRevision($revision);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $plan->method('getPlanCaseload')->willReturn($caseload);
    $plan->method('getRequirements')->willReturn(500000.0);
    $plan->method('getOriginalRequirements')->willReturn(550000.0);
    $plan->method('getTotalFunding')->willReturn(250000.0);
    $plan->method('getOverallFunding')->willReturn(300000.0);

    $values = $resolver->resolve([10 => $plan])[10];
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $values->getSource());
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $values->getSourceForMetric('target'));
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $values->getSourceForMetric('prioritized_target'));
    $this->assertSame(500.0, $values->get('in_need'));
    $this->assertSame(300.0, $values->get('target'));
    $this->assertSame(500000.0, $values->get('requirements'));
    $this->assertSame(550000.0, $values->get('original_requirements'));
    $this->assertSame(250000.0, $values->get('funding'));
    $this->assertSame(50000.0, $values->get('outside_funding'));
    $this->assertTrue($values->hasSourceValues());
    $this->assertSame([100 => $caseload], $values->getCaseloads());
    $this->assertSame(['plan_id:10', 'attachment_id:100'], $values->getCacheTags());
  }

  /**
   * Provides saved revisions that must not affect Country Module resolution.
   */
  public static function countryModuleRevisionProvider(): array {
    return [['GHO'], [Plan::GHO_REVISION_AUTO]];
  }

  /**
   * Tests that prioritized metrics can use a different plan-level source.
   */
  #[DataProvider('prioritizedRevisionProvider')]
  public function testResolvePrioritizedSourceOverride(string $revision): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $caseload = $this->createMock(CaseloadAttachmentInterface::class);
    $caseload->method('getPlanId')->willReturn(10);
    $caseload->method('id')->willReturn(100);
    $caseload->method('getValueCacheTags')->willReturn(['attachment_id:100', 'plan_id:10']);
    $caseload->method('getCaseloadValue')->willReturnMap([
      ['target', NULL, 300],
      ['prioritized_target', NULL, 250],
    ]);
    $attachment_query->method('getAttachmentsByObject')->willReturn([$caseload]);

    $facts = [
      $this->mockFact('target', 999, '2026-10-01'),
      $this->mockFact('prioritized_people_targeted', 999, '2027-01-01'),
      $this->mockFact('prioritized_people_targeted', 200, '2026-10-01', revision: 'PLR'),
      $this->mockFact('prioritized_people_targeted', 150, '2026-10-01', adjusted: TRUE, revision: 'PLR'),
      $this->mockFact('prioritized_total_cost', 700000, '2026-10-01', revision: 'PLR'),
      $this->mockFact('prioritized_total_cost', 600000, '2026-10-01', adjusted: TRUE, revision: 'PLR'),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->mockPlanWithGhoRevision($revision);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $plan->method('getEffectivePrioritizedDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getPlanCaseload')->willReturn($caseload);
    $plan->method('getRequirements')->willReturn(800000.0);

    $values = $resolver->resolveForAggregation([10 => $plan])[10];
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $values->getSource());
    $this->assertSame(Plan::DATA_SOURCE_PLAN, $values->getSourceForMetric('target'));
    $this->assertSame(Plan::DATA_SOURCE_GHO, $values->getSourceForMetric('prioritized_target'));
    $this->assertSame(300.0, $values->get('target'));
    $this->assertSame(150.0, $values->get('prioritized_target'));
    $this->assertSame(800000.0, $values->get('requirements'));
    $this->assertSame(600000.0, $values->get('prioritized_requirements'));
    $this->assertSame(['plan_id:10', 'attachment_id:100'], $values->getCacheTags());
  }

  /**
   * Provides explicit and automatic selection for prioritized GHO overrides.
   */
  public static function prioritizedRevisionProvider(): array {
    return [['PLR'], [Plan::GHO_REVISION_AUTO]];
  }

  /**
   * Tests that a component source override also controls prioritized metrics.
   */
  public function testComponentSourceOverridePinsAllMetrics(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $gho_query->expects($this->never())->method('getFactsForPlans');
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $caseload = $this->createMock(CaseloadAttachmentInterface::class);
    $caseload->method('getPlanId')->willReturn(10);
    $caseload->method('id')->willReturn(100);
    $caseload->method('getCaseloadValue')->willReturnMap([
      ['prioritized_target', NULL, 250],
    ]);
    $attachment_query->method('getAttachmentsByObject')->willReturn([$caseload]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $plan->method('getEffectivePrioritizedDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getPlanCaseload')->willReturn($caseload);

    $values = $resolver->resolve([10 => $plan], Plan::DATA_SOURCE_PLAN)[10];
    $this->assertSame(250.0, $values->get('prioritized_target'));
  }

  /**
   * Tests the historical cumulative reach fallback.
   */
  public function testResolvePlanDataHistoricalReachFallback(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $caseload = $this->createMock(CaseloadAttachmentInterface::class);
    $caseload->method('getPlanId')->willReturn(10);
    $caseload->method('id')->willReturn(100);
    $caseload->method('getCaseloadValue')->willReturnMap([
      ['latest_reach', NULL, NULL],
      ['cumulative_reach', NULL, 175.0],
    ]);
    $attachment_query->method('getAttachmentsByObject')->willReturn([$caseload]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $plan->method('getPlanCaseload')->willReturn($caseload);
    $plan->method('getRequirements')->willReturn(500000.0);

    $values = $resolver->resolve([10 => $plan])[10];
    $this->assertSame(175.0, $values->get('latest_reach'));
    $this->assertSame(500000.0, $values->get('requirements'));
  }

  /**
   * Tests GHO fact selection with canonical FTS funding.
   */
  public function testResolveGhoData(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [
      $this->mockFact('in_need', 400, '2026-10-01'),
      $this->mockFact('in_need', 350, '2026-09-01'),
      $this->mockFact('requirements', 900000, '2026-10-01'),
      $this->mockFact('prioritized_people_targeted', 150, '2026-10-01'),
      $this->mockFact('prioritized_total_cost', 700000, '2026-10-01'),
      $this->mockFact('target', 200, '2026-10-01'),
      $this->mockFact('target', 250, '2026-10-01'),
      $this->mockFact('funding', 100000, '2026-10-01'),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $plan->method('getTotalFunding')->willReturn(250000.0);
    $plan->method('getOverallFunding')->willReturn(300000.0);
    $values = $resolver->resolve([10 => $plan], Plan::DATA_SOURCE_GHO)[10];

    $this->assertSame(Plan::DATA_SOURCE_GHO, $values->getSource());
    $this->assertSame(400.0, $values->get('in_need'));
    $this->assertSame(900000.0, $values->get('requirements'));
    $this->assertSame(150.0, $values->get('prioritized_target'));
    $this->assertSame(700000.0, $values->get('prioritized_requirements'));
    $this->assertFalse($values->has('target'));
    $this->assertSame(250000.0, $values->get('funding'));
    $this->assertSame(50000.0, $values->get('outside_funding'));
    $this->assertTrue($values->hasSourceValues());
    $this->assertSame(['plan_id:10'], $values->getCacheTags());
  }

  /**
   * Tests adjusted plan totals and location fallback handling.
   */
  public function testResolveGhoPlanTotals(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [
      // Prefer the location-neutral Adjusted zero over both Full and locations.
      $this->mockFact('target', 200, '2026-10-01'),
      $this->mockFact('target', 80, '2026-10-01', location_id: 1),
      $this->mockFact('target', 120, '2026-10-01', location_id: 2),
      $this->mockFact('target', 0, '2026-10-01', adjusted: TRUE),
      // Sum non-overlapping locations when no location-neutral total exists.
      $this->mockFact('requirements', 300000, '2026-10-01', location_id: 1),
      $this->mockFact('requirements', 600000, '2026-10-01', location_id: 2),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertSame(0.0, $values->get('target'));
    $this->assertSame(900000.0, $values->get('requirements'));
  }

  /**
   * Tests Adjusted values and their Full fallback for rows and totals.
   */
  #[DataProvider('resolutionMethodProvider')]
  public function testResolveGhoAggregationTotals(string $method): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [
      // An explicit Adjusted zero must not fall back to the Full value.
      $this->mockFact('target', 200, '2026-10-01'),
      $this->mockFact('target', 0, '2026-10-01', adjusted: TRUE),
      // Full remains the fallback when no Adjusted fact exists.
      $this->mockFact('requirements', 900000, '2026-10-01'),
      // Each location independently uses Adjusted with a Full fallback.
      $this->mockFact('in_need', 120, '2026-10-01', location_id: 1),
      $this->mockFact('in_need', 100, '2026-10-01', adjusted: TRUE, location_id: 1),
      $this->mockFact('in_need', 150, '2026-10-01', location_id: 2),
      // A Full plan total must not mask an available Adjusted breakdown.
      $this->mockFact('prioritized_people_targeted', 400, '2026-10-01'),
      $this->mockFact('prioritized_people_targeted', 100, '2026-10-01', adjusted: TRUE, location_id: 1),
      $this->mockFact('prioritized_people_targeted', 200, '2026-10-01', location_id: 2),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->$method([10 => $plan])[10];

    $this->assertSame(0.0, $values->get('target'));
    $this->assertSame(900000.0, $values->get('requirements'));
    $this->assertSame(250.0, $values->get('in_need'));
    $this->assertSame(300.0, $values->get('prioritized_target'));
  }

  /**
   * Provides plan-row and cross-plan resolution entry points.
   */
  public static function resolutionMethodProvider(): array {
    return [['resolve'], ['resolveForAggregation']];
  }

  /**
   * Tests Full plan totals survive partial Full-only location breakdowns.
   */
  #[DataProvider('resolutionMethodProvider')]
  public function testFullPlanTotalWithoutAdjustments(string $method): void {
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($this->createMock(AttachmentQuery::class), $this->createMock(AttachmentPrototypeQuery::class), $gho_query);
    $facts = [
      $this->mockFact('requirements', 1000000, '2026-10-01'),
      $this->mockFact('requirements', 400000, '2026-10-01', location_id: 1),
      $this->mockFact('requirements', 300000, '2026-10-01', location_id: 2),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);
    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);

    $this->assertSame(1000000.0, $resolver->$method([10 => $plan])[10]->get('requirements'));
  }

  /**
   * Tests that conflicting values for one location remain ambiguous.
   */
  #[DataProvider('conflictingAggregationProvider')]
  public function testResolveGhoConflictingLocationValues(bool $adjusted): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [
      $this->mockFact('target', 100, '2026-10-01', adjusted: $adjusted, location_id: 1),
      $this->mockFact('target', 120, '2026-10-01', adjusted: $adjusted, location_id: 1),
      // Conflicting Adjusted data must not silently fall back to Full.
      $this->mockFact('target', 200, '2026-10-01', location_id: 1),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertFalse($values->has('target'));
  }

  /**
   * Provides conflicting Full and Adjusted aggregations.
   */
  public static function conflictingAggregationProvider(): array {
    return ['full' => [FALSE], 'adjusted' => [TRUE]];
  }

  /**
   * Tests that a GHO funding fact is never used as an FTS fallback.
   */
  public function testResolveGhoDataWithoutFtsFunding(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [$this->mockFact('funding', 100000, '2026-10-01')];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertFalse($values->has('funding'));
    $this->assertFalse($values->has('outside_funding'));
    $this->assertFalse($values->hasSourceValues());
  }

  /**
   * Tests that canonical FTS funding is not treated as GHO source data.
   */
  public function testGhoSourceAvailabilityExcludesFtsFunding(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $gho_query->method('getFactsForPlans')->with([10])->willReturn([]);

    $plan = $this->mockPlanWithGhoRevision();
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getTotalFunding')->willReturn(250000.0);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertSame(250000.0, $values->get('funding'));
    $this->assertFalse($values->hasSourceValues());
  }

  /**
   * Tests explicit/automatic selection before date and aggregation resolution.
   */
  #[DataProvider('ghoRevisionProvider')]
  public function testGhoRevisionSelection(string $revision, bool $aggregate, float $expected): void {
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($this->createMock(AttachmentQuery::class), $this->createMock(AttachmentPrototypeQuery::class), $gho_query);
    $facts = [
      $this->mockFact('target', 300, '2027-01-01'),
      $this->mockFact('target', 250, '2027-01-01', adjusted: TRUE),
      $this->mockFact('in_need', 900, '2027-01-01'),
      $this->mockFact('target', 200, '2026-12-01', revision: 'PLO'),
      $this->mockFact('target', 150, '2026-12-01', adjusted: TRUE, revision: 'PLO'),
      $this->mockFact('target', 999, '2027-02-01', sector_id: 1, revision: 'PLO'),
      $this->mockFact('target', 0, '2026-12-15', revision: 'PLR'),
      $this->mockFact('target', 0, '2026-12-15', adjusted: TRUE, revision: 'PLR'),
      $this->mockFact('target', 9999, '2027-03-01', revision: 'GHU'),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);
    $plan = $this->mockPlanWithGhoRevision($revision);
    // A component pin uses its explicit revision independently of the plan.
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_PLAN);
    $plan->method('getTotalFunding')->willReturn(100.0);
    $values = ($aggregate ? $resolver->resolveForAggregation([10 => $plan], Plan::DATA_SOURCE_GHO, $revision) : $resolver->resolve([10 => $plan], Plan::DATA_SOURCE_GHO, $revision))[10];

    $this->assertSame($expected, $values->get('target'));
    $this->assertSame(in_array($revision, ['GHO', Plan::GHO_REVISION_AUTO], TRUE) ? 900.0 : NULL, $values->get('in_need'));
    $this->assertSame(100.0, $values->get('funding'));
    $this->assertSame(Plan::DATA_SOURCE_GHO, $values->getSource());
  }

  /**
   * Provides explicit revisions for individual plans and aggregate totals.
   */
  public static function ghoRevisionProvider(): array {
    return [
      'GHO plan Adjusted' => ['GHO', FALSE, 250.0],
      'GHO Adjusted' => ['GHO', TRUE, 250.0],
      'GHO Revised plan Full fallback' => ['GHU', FALSE, 9999.0],
      'GHO Revised aggregate Full fallback' => ['GHU', TRUE, 9999.0],
      'Plan Original plan Adjusted' => ['PLO', FALSE, 150.0],
      'Plan Original Adjusted' => ['PLO', TRUE, 150.0],
      'Plan Revised plan Adjusted zero' => ['PLR', FALSE, 0.0],
      'Plan Revised Adjusted zero' => ['PLR', TRUE, 0.0],
      'Auto plan Adjusted' => [Plan::GHO_REVISION_AUTO, FALSE, 0.0],
      'Auto Adjusted' => [Plan::GHO_REVISION_AUTO, TRUE, 0.0],
    ];
  }

  /**
   * Tests real fact hydration and Total Cost resolution across the rename.
   */
  #[DataProvider('revisedNameProvider')]
  public function testRenamedRevisedRequirements(string $name, string $revision): void {
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($this->createMock(AttachmentQuery::class), $this->createMock(AttachmentPrototypeQuery::class), $gho_query);
    $fact = new GhoFact((object) [
      'Id' => 1,
      'PlanId' => 10,
      'MetricTypeId' => 7,
      'RevisionStateId' => 2,
      'ValueNum' => 200,
      'AsOfDate' => '2026-12-01',
      'revisionState' => (object) ['Id' => 2, 'Name' => $name, 'ReferenceCode' => 'PLR'],
      'metricType' => (object) ['Id' => 7, 'Name' => 'Total Cost', 'HPCType' => 'totalCost'],
      'aggregationType' => (object) ['Id' => 2, 'Name' => 'Full'],
    ]);
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => [$fact]]);
    $plan = $this->mockPlanWithGhoRevision($revision);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);

    $this->assertSame(200.0, $resolver->resolve([10 => $plan])[10]->get('requirements'));
    $this->assertSame(200.0, $resolver->resolveForAggregation([10 => $plan])[10]->get('requirements'));
  }

  /**
   * Provides Data Store names before and after the planned rename.
   */
  public static function revisedNameProvider(): array {
    return [
      ['Current', 'PLR'],
      ['PlanRevised', 'PLR'],
      ['Current', Plan::GHO_REVISION_AUTO],
      ['PlanRevised', Plan::GHO_REVISION_AUTO],
    ];
  }

  /**
   * Tests per-metric priority without mixing revisions within metric totals.
   */
  public function testAutomaticRevisionPriority(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $attachment_query->expects($this->never())->method('getAttachmentsByObject');
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $this->createMock(AttachmentPrototypeQuery::class), $gho_query);
    $facts = [
      $this->mockFact('target', 1000, '2027-01-01'),
      $this->mockFact('target', 800, '2026-01-01', revision: 'GHU'),
      $this->mockFact('target', 600, '2026-01-01', revision: 'PLO'),
      $this->mockFact('target', 0, '2026-01-01', revision: 'PLR'),
      $this->mockFact('target', 0, '2026-01-01', adjusted: TRUE, revision: 'PLR'),
      $this->mockFact('requirements', 100, '2026-01-01'),
      $this->mockFact('requirements', 200, '2026-01-01', revision: 'GHU'),
      $this->mockFact('requirements', 300, '2026-01-01', revision: 'PLO'),
      $this->mockFact('requirements', 250, '2026-01-01', adjusted: TRUE, revision: 'PLO'),
      $this->mockFact('in_need', 100, '2026-01-01'),
      $this->mockFact('in_need', 200, '2026-01-01', revision: 'GHU'),
      $this->mockFact('in_need', 150, '2026-01-01', adjusted: TRUE, revision: 'GHU'),
      $this->mockFact('expected_reach', 100, '2026-01-01'),
      $this->mockFact('expected_reach', 70, '2026-01-01', adjusted: TRUE),
      $this->mockFact('expected_reach', 999, '2026-01-01', sector_id: 1, revision: 'PLR'),
      // An Adjusted-only revision must not change the version used in totals.
      $this->mockFact('population', 1000, '2026-01-01'),
      $this->mockFact('population', 900, '2026-01-01', adjusted: TRUE, revision: 'PLR'),
      // Never fill missing locations with rows from a lower-priority version.
      $this->mockFact('prioritized_people_targeted', 100, '2026-01-01', location_id: 1, revision: 'PLO'),
      $this->mockFact('prioritized_people_targeted', 200, '2026-01-01', location_id: 2, revision: 'PLO'),
      $this->mockFact('prioritized_people_targeted', 70, '2026-01-01', location_id: 1, revision: 'PLR'),
      $this->mockFact('prioritized_people_targeted', 50, '2026-01-01', adjusted: TRUE, location_id: 1, revision: 'PLR'),
      $this->mockFact('funding', 999, '2026-01-01', revision: 'PLR'),
      $this->mockFact('latest_reach', 999, '2026-01-01', revision: 'UNKNOWN'),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);
    $plan = $this->mockPlanWithGhoRevision(Plan::GHO_REVISION_AUTO);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getTotalFunding')->willReturn(20.0);
    $values = $resolver->resolve([10 => $plan])[10];
    $totals = $resolver->resolveForAggregation([10 => $plan])[10];

    $this->assertSame(0.0, $values->get('target'));
    $this->assertSame(0.0, $totals->get('target'));
    $this->assertSame(250.0, $values->get('requirements'));
    $this->assertSame(250.0, $totals->get('requirements'));
    $this->assertSame(150.0, $values->get('in_need'));
    $this->assertSame(150.0, $totals->get('in_need'));
    $this->assertSame(70.0, $values->get('expected_reach'));
    $this->assertSame(70.0, $totals->get('expected_reach'));
    $this->assertSame(1000.0, $values->get('total_population'));
    $this->assertSame(1000.0, $totals->get('total_population'));
    $this->assertSame(50.0, $values->get('prioritized_target'));
    $this->assertSame(50.0, $totals->get('prioritized_target'));
    $this->assertSame(20.0, $values->get('funding'));
    $this->assertNull($values->get('latest_reach'));
  }

  /**
   * Tests that plans in the same query retain independent revision choices.
   */
  public function testIndependentRevisionsAndMissingSelectedRevision(): void {
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($this->createMock(AttachmentQuery::class), $this->createMock(AttachmentPrototypeQuery::class), $gho_query);
    $facts = [
      $this->mockFact('target', 100, '2027-01-01'),
      $this->mockFact('target', 200, '2027-01-01', revision: 'PLO'),
    ];
    $gho_query->expects($this->once())->method('getFactsForPlans')->with([10, 11, 12])->willReturn([
      10 => $facts,
      11 => $facts,
      12 => $facts,
    ]);
    $plans = [];
    foreach ([10 => 'GHO', 11 => 'PLO', 12 => 'PLR'] as $id => $revision) {
      $plans[$id] = $this->mockPlanWithGhoRevision($revision);
      $plans[$id]->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
      $plans[$id]->method('getTotalFunding')->willReturn(50.0);
    }
    $values = $resolver->resolve($plans);

    $this->assertSame(100.0, $values[10]->get('target'));
    $this->assertSame(200.0, $values[11]->get('target'));
    $this->assertNull($values[12]->get('target'));
    $this->assertFalse($values[12]->hasSourceValues());
    $this->assertSame(50.0, $values[12]->get('funding'));
  }

  /**
   * Tests component overrides for rows and totals without changing the plans.
   */
  #[DataProvider('componentRevisionProvider')]
  public function testComponentRevisionOverride(?string $source, ?string $revision, float $first, float $second): void {
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($this->createMock(AttachmentQuery::class), $this->createMock(AttachmentPrototypeQuery::class), $gho_query);
    $facts = [
      $this->mockFact('target', 100, '2026-01-01', revision: 'GHO'),
      $this->mockFact('target', 80, '2026-01-01', adjusted: TRUE, revision: 'GHO'),
      $this->mockFact('target', 200, '2026-01-01', revision: 'PLO'),
      $this->mockFact('target', 160, '2026-01-01', adjusted: TRUE, revision: 'PLO'),
      $this->mockFact('target', 300, '2026-01-01', revision: 'PLR'),
      $this->mockFact('target', 240, '2026-01-01', adjusted: TRUE, revision: 'PLR'),
    ];
    $gho_query->method('getFactsForPlans')->willReturn([10 => $facts, 11 => $facts]);
    $plans = [10 => $this->mockPlanWithGhoRevision('GHO'), 11 => $this->mockPlanWithGhoRevision('PLO')];
    foreach ($plans as $plan) {
      $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
      $plan->method('getTotalFunding')->willReturn(50.0);
    }
    $values = $resolver->resolve($plans, $source, $revision);
    $totals = $resolver->resolveForAggregation($plans, $source, $revision);
    foreach ([10 => $first, 11 => $second] as $id => $expected) {
      $this->assertSame($expected, $values[$id]->get('target'));
      $this->assertSame($values[$id]->get('target'), $totals[$id]->get('target'));
      $this->assertSame(50.0, $values[$id]->get('funding'));
    }
    $this->assertSame('GHO', $plans[10]->getGhoRevision());
    $this->assertSame('PLO', $plans[11]->getGhoRevision());
  }

  /**
   * Provides Auto defaults, valid overrides and inactive saved choices.
   */
  public static function componentRevisionProvider(): array {
    return [
      'missing revision uses Auto' => ['gho', NULL, 240.0, 240.0],
      'obsolete inheritance option uses Auto' => ['gho', 'default', 240.0, 240.0],
      'invalid revision uses Auto' => ['gho', 'unsupported', 240.0, 240.0],
      'explicit GHO' => ['gho', 'GHO', 80.0, 80.0],
      'explicit Plan Original' => ['gho', 'PLO', 160.0, 160.0],
      'explicit Plan Revised' => ['gho', 'PLR', 240.0, 240.0],
      'Auto overrides explicit plan choices' => ['gho', 'auto', 240.0, 240.0],
      'inactive without a GHO source pin' => [NULL, 'PLR', 80.0, 160.0],
    ];
  }

  /**
   * Creates the resolver with controlled query plugins.
   */
  private function createResolver(AttachmentQuery $attachment_query, AttachmentPrototypeQuery $prototype_query, GhoFactQuery $gho_query, ?PlanPublication $publication = NULL, bool $can_preview = FALSE): PlanMetricResolver {
    $manager = $this->createMock(FabricQueryManager::class);
    $manager->method('createInstance')->willReturnCallback(fn (string $plugin_id) => match ($plugin_id) {
      'attachment' => $attachment_query,
      'attachment_prototype' => $prototype_query,
      'gho_fact' => $gho_query,
    });
    if (!$publication) {
      $publication = $this->createMock(PlanPublication::class);
      $publication->method('isAllowed')->willReturn(TRUE);
    }
    $account = $this->createMock(AccountProxyInterface::class);
    $account->method('hasPermission')->with('manage gho publication')->willReturn($can_preview);
    return new PlanMetricResolver($manager, $publication, $account);
  }

  /**
   * Mocks a controlled GHO fact.
   */
  private function mockFact(string $metric, float $value, string $as_of_date, ?int $sector_id = NULL, bool $adjusted = FALSE, ?int $location_id = NULL, string $revision = RevisionState::REFERENCE_CODE_GHO): GhoFact {
    $fact = $this->createMock(GhoFact::class);
    // Revisions deliberately share an ID and label to catch ID/name filtering.
    $fact->method('getRevisionState')->willReturn(new RevisionState((object) [
      'Id' => 3,
      'Name' => 'Revision',
      'ReferenceCode' => $revision,
    ]));
    $fact->method('getSectorId')->willReturn($sector_id);
    $fact->method('getMetricName')->willReturn($metric);
    $fact->method('getValue')->willReturn($value);
    $fact->method('getAsOfDate')->willReturn($as_of_date);
    $fact->method('getLocationId')->willReturn($location_id);
    $fact->method('isAdjustedAggregation')->willReturn($adjusted);
    $fact->method('isFullAggregation')->willReturn(!$adjusted);
    return $fact;
  }

  /**
   * Mocks a plan with a configured GHO revision.
   */
  private function mockPlanWithGhoRevision(string $revision = RevisionState::REFERENCE_CODE_GHO): Plan {
    $plan = $this->createMock(Plan::class);
    $plan->method('getGhoRevision')->willReturn($revision);
    return $plan;
  }

}
