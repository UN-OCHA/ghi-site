<?php

namespace Drupal\Tests\ghi_plans\Unit;

use Drupal\ghi_gho\GhoPublication;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\PlanPublication;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests whole-plan publication gating and effective component sources.
 */
#[Group('ghi_plans')]
class PlanPublicationTest extends UnitTestCase {

  /**
   * Tests an existing site can bootstrap its update without exposing GHO.
   */
  public function testMissingPublicationReaderDuringUpdate(): void {
    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn('gho');
    $policy = new PlanPublication(NULL);
    $this->assertFalse($policy->isAllowed($plan));
    $this->assertTrue($policy->isAllowed($plan, 'plan'));
  }

  /**
   * Tests that GHO in either effective source requires publication.
   */
  #[DataProvider('publicationCases')]
  public function testEligibility(string $source, string $prioritized_source, ?string $override, bool $published, bool $expected): void {
    $plan = $this->createMock(Plan::class);
    $plan->method('getPlanDataSource')->willReturn($source);
    $plan->method('getEffectivePrioritizedDataSource')->willReturn($prioritized_source);
    $plan->method('getYear')->willReturn(2027);
    $publication = $this->createMock(GhoPublication::class);
    $publication->method('isPublished')->with(2027)->willReturn($published);
    $policy = new PlanPublication($publication);
    $this->assertSame($expected, $policy->isAllowed($plan, $override));
  }

  /**
   * Provides primary, prioritized and pinned source combinations.
   */
  public static function publicationCases(): array {
    return [
      'Country Module independent' => ['plan', 'plan', NULL, FALSE, TRUE],
      'GHO draft' => ['gho', 'gho', NULL, FALSE, FALSE],
      'mixed draft' => ['plan', 'gho', NULL, FALSE, FALSE],
      'reverse mixed draft' => ['gho', 'plan', NULL, FALSE, FALSE],
      'GHO published' => ['gho', 'gho', NULL, TRUE, TRUE],
      'mixed published' => ['plan', 'gho', NULL, TRUE, TRUE],
      'GHO pin draft' => ['plan', 'plan', 'gho', FALSE, FALSE],
      'Country Module pin' => ['gho', 'gho', 'plan', FALSE, TRUE],
    ];
  }

}
