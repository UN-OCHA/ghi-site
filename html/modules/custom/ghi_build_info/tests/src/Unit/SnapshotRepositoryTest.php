<?php

namespace Drupal\Tests\ghi_build_info\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\ghi_build_info\ActivityInfo\SnapshotCompiler;
use Drupal\ghi_build_info\ActivityInfo\SnapshotRepository;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests retaining raw snapshots without importing entities or partial bundles.
 */
#[Group('ghi_build_info')]
class SnapshotRepositoryTest extends UnitTestCase {

  /**
   * Tests source IDs and inspection snapshots survive repository recreation.
   */
  public function testStoreAndRead(): void {
    $cache = new MemoryBackend($this->createMock(TimeInterface::class));
    $repository = new SnapshotRepository($cache, new SnapshotCompiler());
    $module = json_decode(file_get_contents(__DIR__ . '/../../fixtures/activityinfo-source.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $snapshot = [
      'format' => 'ha-activityinfo-build-info-snapshot',
      'version' => 1,
      'fetchedAt' => '2026-12-16T12:00:00Z',
      'modules' => [$module],
    ];
    $this->assertSame(['test-database' => 'Synthetic module'], $repository->store($snapshot));
    $repository = new SnapshotRepository($cache, new SnapshotCompiler());
    $this->assertSame($module, $repository->get('test-database')['module']);
    $this->assertNull($repository->get('unknown'));
  }

  /**
   * Tests validation completes before any existing snapshot is replaced.
   */
  public function testInvalidBundleKeepsPreviousSnapshot(): void {
    $cache = new MemoryBackend($this->createMock(TimeInterface::class));
    $repository = new SnapshotRepository($cache, new SnapshotCompiler());
    $module = json_decode(file_get_contents(__DIR__ . '/../../fixtures/activityinfo-source.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $snapshot = [
      'format' => 'ha-activityinfo-build-info-snapshot',
      'version' => 1,
      'fetchedAt' => '2026-12-16T12:00:00Z',
      'modules' => [$module],
    ];
    $repository->store($snapshot);
    $invalid = $module;
    $invalid['id'] = 'another-database';
    unset($invalid['tables']);
    $snapshot['modules'][0]['label'] = 'Must not be saved';
    $snapshot['modules'][] = $invalid;
    try {
      $repository->store($snapshot);
      $this->fail('Invalid snapshot was accepted.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame($module, $repository->get('test-database')['module']);
    }
  }

}
