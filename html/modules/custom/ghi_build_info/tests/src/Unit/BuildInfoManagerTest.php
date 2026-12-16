<?php

namespace Drupal\Tests\ghi_build_info\Unit;

use Drupal\ghi_build_info\BuildInfoManager;
use Drupal\ghi_build_info\BuildInfoProviderInterface;
use Drupal\ghi_build_info\Definition\BuildInfoCatalog;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests explicit source selection and request-local memoization.
 */
#[Group('ghi_build_info')]
class BuildInfoManagerTest extends UnitTestCase {

  /**
   * Tests that a provider is called once for each requested source.
   */
  public function testRequestLocalCatalog(): void {
    $catalog = new BuildInfoCatalog(['definitions' => []]);
    $provider = $this->createMock(BuildInfoProviderInterface::class);
    $provider->method('getId')->willReturn('test');
    $provider->expects($this->once())->method('getCatalog')->with('source')->willReturn($catalog);
    $manager = new BuildInfoManager();
    $manager->addProvider($provider);
    $this->assertSame($catalog, $manager->getCatalog('test', 'source'));
    $this->assertSame($catalog, $manager->getCatalog('test', 'source'));
  }

  /**
   * Tests unavailable metadata does not fall back to another provider.
   */
  public function testNoImplicitFallback(): void {
    $provider = $this->createMock(BuildInfoProviderInterface::class);
    $provider->method('getId')->willReturn('test');
    $provider->expects($this->once())->method('getCatalog')->willReturn(NULL);
    $manager = new BuildInfoManager();
    $manager->addProvider($provider);
    $this->assertNull($manager->getCatalog('test', 'missing'));
    $this->assertNull($manager->getCatalog('test', 'missing'));
    $this->expectException(\InvalidArgumentException::class);
    $manager->getCatalog('other-provider', 'missing');
  }

}
