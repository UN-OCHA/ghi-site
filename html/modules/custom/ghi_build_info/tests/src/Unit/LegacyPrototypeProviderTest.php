<?php

namespace Drupal\Tests\ghi_build_info\Unit;

use Drupal\ghi_build_info\Definition\AttachmentDefinition;
use Drupal\ghi_build_info\CatalogBuilder;
use Drupal\ghi_build_info\Provider\LegacyPrototypeProvider;
use Drupal\ghi_plans\ApiObjects\Prototypes\AttachmentPrototype;
use Drupal\hpc_api\Query\FabricQueryManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests preserved legacy identities through the common metadata model.
 */
#[Group('ghi_build_info')]
class LegacyPrototypeProviderTest extends UnitTestCase {

  /**
   * Tests original indexes, canonical keys and aliases remain resolvable.
   */
  public function testLegacyFieldAliases(): void {
    $prototype = new AttachmentPrototype((object) [
      'Id' => 100,
      'PlanId' => 1501,
      'RefCode' => 'BF',
      'Type' => 'caseload',
      'Value' => (object) [
        'name' => (object) ['en' => 'Caseload'],
        'metrics' => [
          (object) ['name' => (object) ['en' => 'In need'], 'type' => 'inNeed'],
          (object) ['name' => (object) ['en' => 'Target'], 'type' => 'target'],
        ],
        'measureFields' => [
          (object) ['name' => (object) ['en' => 'Reached'], 'type' => 'cumulativeReach'],
        ],
      ],
    ]);
    $provider = new LegacyPrototypeProvider($this->createMock(FabricQueryManager::class));
    $raw = $provider->normalizePrototype($prototype);
    $catalog = (new CatalogBuilder())->build([
      'provider' => 'legacy',
      'source_id' => '1501',
      'definitions' => [$raw],
    ]);
    $definitions = $catalog->getDefinitions();
    $definition = reset($definitions);
    $this->assertSame('legacy:1501:100', $catalog->getDebugInfo()['source_catalog']['definitions'][0]['id']);
    $this->assertSame('planning.in_need', $definition->resolveField(0)['key']);
    $this->assertSame('planning.target', $definition->resolveField('1')['key']);
    $this->assertSame('planning.target', $definition->resolveField('01')['key']);
    $this->assertNull($definition->resolveField(1.5));
    $this->assertNull($definition->resolveField(FALSE));
    $this->assertSame('monitoring.cumulative_reach', $definition->resolveField('cumulative_reach')['key']);
    $this->assertSame('monitoring.cumulative_reach', $definition->resolveField(2)['key']);
    $this->assertArrayNotHasKey('legacy_definition', $definition->getFields()[0]);
    $this->assertSame('In need', $definition->getFieldOptions('planning')['planning.in_need']);
  }

  /**
   * Tests ambiguous aliases are not resolved to the first field.
   */
  public function testAmbiguousAlias(): void {
    $definition = new AttachmentDefinition([
      'fields' => [
        ['key' => 'planning.in_need'],
        ['key' => 'needs.in_need'],
      ],
    ], ['in_need' => ['planning.in_need', 'needs.in_need']]);
    $this->assertNull($definition->resolveField('in_need'));
    $this->assertSame('needs.in_need', $definition->resolveField('needs.in_need')['key']);
  }

}
