<?php

namespace Drupal\Tests\ghi_menu\Unit;

use Drupal\Core\Entity\EntityAutocompleteMatcherInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ghi_base_objects\Entity\BaseObjectInterface;
use Drupal\ghi_menu\GhiEntityAutocompleteMatcher;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Tests consistent reference values independently of decorated View labels.
 */
#[Group('ghi_menu')]
class GhiEntityAutocompleteMatcherTest extends UnitTestCase {

  /**
   * Tests that Plan suggestions retain country context only in their labels.
   */
  public function testPlanCountryContext(): void {
    $inner = $this->createMock(EntityAutocompleteMatcherInterface::class);
    $inner->method('getMatches')->willReturn([
      [
        'value' => 'Regional response · 2027 · Country A, Country B (42)',
        'label' => 'Regional response · 2027 · Country A, Country B',
      ],
    ]);
    $plan = $this->createMock(BaseObjectInterface::class);
    $plan->method('bundle')->willReturn('plan');
    $plan->method('label')->willReturn('Regional response');
    $plan->method('id')->willReturn(42);
    $plan->method('isNew')->willReturn(FALSE);
    $plan->method('access')->with('view label')->willReturn(TRUE);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn([42 => $plan]);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('base_object')->willReturn($storage);
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->with($plan)->willReturn($plan);
    $container = new ContainerBuilder();
    $container->set('entity.repository', $repository);
    \Drupal::setContainer($container);

    $matcher = new GhiEntityAutocompleteMatcher($inner, $this->createMock(SelectionPluginManagerInterface::class), $entity_type_manager);
    $matches = $matcher->getMatches('base_object', 'views', [], 'Regional');
    $this->assertSame('Regional response (42)', $matches[0]['value']);
    $this->assertSame('Regional response · 2027 · Country A, Country B', $matches[0]['label']);
  }

  /**
   * Tests that View formatting is excluded from selection values.
   */
  #[DataProvider('titles')]
  public function testDecoratedViewLabel(string $title, string $value, string $label): void {
    $handler = $this->createMock(SelectionInterface::class);
    $handler->method('getReferenceableEntities')->willReturn(['article' => [42 => '<span>A title, with context (Article page)</span>']]);
    $selection_manager = $this->createMock(SelectionPluginManagerInterface::class);
    $selection_manager->method('getInstance')->willReturn($handler);
    $node = $this->createMock(NodeInterface::class);
    $node->method('getTitle')->willReturn($title);
    $node->method('isPublished')->willReturn(TRUE);
    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('label')->willReturn('Article page');
    $node_storage = $this->createMock(EntityStorageInterface::class);
    $node_storage->method('loadMultiple')->willReturn([42 => $node]);
    $type_storage = $this->createMock(EntityStorageInterface::class);
    $type_storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnMap([
      ['node', $node_storage],
      ['node_type', $type_storage],
    ]);
    $matcher = new GhiEntityAutocompleteMatcher($this->createMock(EntityAutocompleteMatcherInterface::class), $selection_manager, $entity_type_manager);
    $matcher->setStringTranslation($this->getStringTranslationStub());
    $matches = $matcher->getMatches('node', 'views', [], 'A title');
    $this->assertSame($value, $matches[0]['value']);
    $this->assertStringContainsString('<span class="ghi-autocomplete-suggestion__title">' . $label . '</span>', $matches[0]['label']);
    $this->assertStringContainsString('<span class="ghi-autocomplete-suggestion__metadata">Type: Article page</span>', $matches[0]['label']);
  }

  /**
   * Provides titles requiring reference quoting or HTML escaping.
   *
   * @return array
   *   The title, selected value, and displayed label.
   */
  public static function titles(): array {
    return [
      'comma' => ['A title, with context', '"A title, with context (42)"', 'A title, with context'],
      'markup' => [
        '<img src=x onerror=alert(1)>Plain title',
        'Plain title (42)',
        '&lt;img src=x onerror=alert(1)&gt;Plain title',
      ],
    ];
  }

}
