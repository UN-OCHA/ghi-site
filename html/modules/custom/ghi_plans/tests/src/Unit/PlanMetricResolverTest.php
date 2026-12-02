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
use Drupal\hpc_api\Query\FabricQueryManager;
use Drupal\Tests\UnitTestCase;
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
  public function testDraftDataOnlyAvailableInAuthorizedPreview(): void {
    $attachments = $this->createMock(AttachmentQuery::class);
    $attachments->expects($this->never())->method('getAttachmentsByObject');
    $prototypes = $this->createMock(AttachmentPrototypeQuery::class);
    $facts = $this->createMock(GhoFactQuery::class);
    $facts->expects($this->once())->method('getFactsForPlans')->willReturn([
      10 => [$this->mockFact('target', 0, '2026-12-01')],
    ]);
    $publication = $this->createMock(PlanPublication::class);
    $publication->method('isAllowed')->willReturn(FALSE);
    $resolver = $this->createResolver($attachments, $prototypes, $facts, $publication, TRUE);
    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getEffectivePrioritizedDataSource')->willReturn(Plan::DATA_SOURCE_GHO);

    $this->assertSame([], $resolver->resolve([10 => $plan]));
    $this->assertSame([], $resolver->resolveForAggregation([10 => $plan]));
    $preview = $resolver->resolveForPreview([10 => $plan]);
    $this->assertSame(0.0, $preview[10]->get('target'));
    $this->assertSame('2026-12-01', $preview[10]->getSourceAsOfDate());
    $this->assertSame([], $resolver->resolve([10 => $plan]));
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
  public function testResolvePlanData(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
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

    $plan = $this->createMock(Plan::class);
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
   * Tests that prioritized metrics can use a different plan-level source.
   */
  public function testResolvePrioritizedSourceOverride(): void {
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
      $this->mockFact('prioritized_people_targeted', 200, '2026-10-01'),
      $this->mockFact('prioritized_people_targeted', 150, '2026-10-01', adjusted: TRUE),
      $this->mockFact('prioritized_total_cost', 700000, '2026-10-01'),
      $this->mockFact('prioritized_total_cost', 600000, '2026-10-01', adjusted: TRUE),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->createMock(Plan::class);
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

    $plan = $this->createMock(Plan::class);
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

    $plan = $this->createMock(Plan::class);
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

    $plan = $this->createMock(Plan::class);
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
   * Tests Full plan totals and location fallback handling.
   */
  public function testResolveGhoPlanTotals(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [
      // Prefer the location-neutral Full total over its location breakdown.
      $this->mockFact('target', 200, '2026-10-01'),
      $this->mockFact('target', 80, '2026-10-01', location_id: 1),
      $this->mockFact('target', 120, '2026-10-01', location_id: 2),
      $this->mockFact('target', 0, '2026-10-01', adjusted: TRUE),
      // Sum non-overlapping locations when no location-neutral total exists.
      $this->mockFact('requirements', 300000, '2026-10-01', location_id: 1),
      $this->mockFact('requirements', 600000, '2026-10-01', location_id: 2),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertSame(200.0, $values->get('target'));
    $this->assertSame(900000.0, $values->get('requirements'));
  }

  /**
   * Tests Adjusted values and their Full fallback for aggregated totals.
   */
  public function testResolveGhoAggregationTotals(): void {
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

    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->resolveForAggregation([10 => $plan])[10];

    $this->assertSame(0.0, $values->get('target'));
    $this->assertSame(900000.0, $values->get('requirements'));
    $this->assertSame(250.0, $values->get('in_need'));
    $this->assertSame(300.0, $values->get('prioritized_target'));
  }

  /**
   * Tests that conflicting values for one location remain ambiguous.
   */
  public function testResolveGhoConflictingLocationValues(): void {
    $attachment_query = $this->createMock(AttachmentQuery::class);
    $prototype_query = $this->createMock(AttachmentPrototypeQuery::class);
    $gho_query = $this->createMock(GhoFactQuery::class);
    $resolver = $this->createResolver($attachment_query, $prototype_query, $gho_query);

    $facts = [
      $this->mockFact('target', 100, '2026-10-01', location_id: 1),
      $this->mockFact('target', 120, '2026-10-01', location_id: 1),
    ];
    $gho_query->method('getFactsForPlans')->with([10])->willReturn([10 => $facts]);

    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertFalse($values->has('target'));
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

    $plan = $this->createMock(Plan::class);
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

    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn(Plan::DATA_SOURCE_GHO);
    $plan->method('getTotalFunding')->willReturn(250000.0);
    $values = $resolver->resolve([10 => $plan])[10];

    $this->assertSame(250000.0, $values->get('funding'));
    $this->assertFalse($values->hasSourceValues());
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
  private function mockFact(string $metric, float $value, string $as_of_date, ?int $sector_id = NULL, bool $adjusted = FALSE, ?int $location_id = NULL): GhoFact {
    $fact = $this->createMock(GhoFact::class);
    $fact->method('isGhoRevision')->willReturn(TRUE);
    $fact->method('getSectorId')->willReturn($sector_id);
    $fact->method('getMetricName')->willReturn($metric);
    $fact->method('getValue')->willReturn($value);
    $fact->method('getAsOfDate')->willReturn($as_of_date);
    $fact->method('getLocationId')->willReturn($location_id);
    $fact->method('isAdjustedAggregation')->willReturn($adjusted);
    $fact->method('isFullAggregation')->willReturn(!$adjusted);
    return $fact;
  }

}
