<?php

namespace Drupal\Tests\hpc_api\Unit;

use Drupal\hpc_api\ApiObjects\Types\RevisionState;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests stable revision identifiers independently of Data Store names.
 */
class RevisionStateTest extends UnitTestCase {

  /**
   * Tests that renaming Current preserves legacy attachment keys.
   */
  #[DataProvider('revisedNameProvider')]
  public function testPlanRevisedRename(string $name): void {
    $state = new RevisionState((object) ['Id' => 2, 'Name' => $name, 'ReferenceCode' => 'PLR']);

    $this->assertSame($name, $state->getName());
    $this->assertSame('PLR', $state->getReferenceCode());
    $this->assertSame('current', $state->getMachineName());
    $this->assertTrue($state->isCurrent());
    $this->assertFalse($state->isPlanOriginal());
    $this->assertFalse($state->isGho());
  }

  /**
   * Provides Data Store names before and after the planned rename.
   */
  public static function revisedNameProvider(): array {
    return [
      'existing name' => ['Current'],
      'renamed state' => ['PlanRevised'],
    ];
  }

  /**
   * Tests that legacy objects without a reference code keep their keys.
   */
  public function testLegacyStateWithoutReferenceCode(): void {
    foreach ([1 => 'original', 2 => 'current', 3 => 'gho'] as $id => $key) {
      $state = new RevisionState((object) ['Id' => $id, 'Name' => 'Renamed']);
      $this->assertNull($state->getReferenceCode());
      $this->assertSame($key, $state->getMachineName());
    }
  }

}
