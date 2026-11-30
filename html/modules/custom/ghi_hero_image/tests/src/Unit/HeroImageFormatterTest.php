<?php

namespace Drupal\Tests\ghi_hero_image\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Utility\LinkGeneratorInterface;
use Drupal\ghi_hero_image\HeroImageManager;
use Drupal\ghi_hero_image\Plugin\Field\FieldFormatter\HeroImageFormatter;
use Drupal\ghi_sections\Entity\Section;
use Drupal\ghi_subpages\Entity\SubpageNodeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests hero image inheritance when no image is available.
 */
#[Group('ghi_hero_image')]
class HeroImageFormatterTest extends UnitTestCase {

  /**
   * The formatter under test.
   *
   * @var \Drupal\ghi_hero_image\Plugin\Field\FieldFormatter\HeroImageFormatter
   */
  private HeroImageFormatter $formatter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $responsive_image_storage = $this->createMock(EntityStorageInterface::class);
    $responsive_image_storage->method('load')->with('hero')->willReturn(NULL);
    $image_storage = $this->createMock(EntityStorageInterface::class);
    $image_storage->method('loadMultiple')->with([])->willReturn([]);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnMap([
      ['responsive_image_style', $responsive_image_storage],
      ['image_style', $image_storage],
    ]);

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('link_generator', $this->createMock(LinkGeneratorInterface::class));
    $container->set('current_user', $this->createMock(AccountInterface::class));
    $container->set('file_url_generator', $this->createMock(FileUrlGeneratorInterface::class));
    $container->set('hero_image.manager', $this->createMock(HeroImageManager::class));
    $this->formatter = HeroImageFormatter::create($container, [
      'field_definition' => $this->createMock(FieldDefinitionInterface::class),
      'settings' => HeroImageFormatter::defaultSettings(),
      'label' => 'hidden',
      'view_mode' => 'default',
      'third_party_settings' => [],
    ], 'ghi_hero_image', []);
  }

  /**
   * Tests that unavailable inheritance renders no image instead of an error.
   */
  public function testInheritanceWithoutImage(): void {
    $entity = $this->createMock(FieldableEntityInterface::class);
    $entity->method('getFieldDefinitions')->willReturn([]);
    $items = $this->mockInheritedImageField($entity);

    // Use view() so Drupal's render-array handling also checks the result.
    $build = $this->formatter->view($items, 'en');

    $this->assertSame([], Element::children($build));
  }

  /**
   * Tests subpages whose parent also inherits without an available image.
   */
  public function testSubpageInheritsUnavailableParentImage(): void {
    $parent = $this->createMock(Section::class);
    $parent->method('getFieldDefinitions')->willReturn([]);
    $parent_image = $this->mockInheritedImageField($parent);
    $parent->method('getImage')->willReturn($parent_image);
    $parent_image->method('view')->willReturnCallback(fn(array $settings) => $this->formatter->view($parent_image, 'en'));

    $subpage = $this->createMock(SubpageNodeInterface::class);
    $subpage->method('getParentBaseNode')->willReturn($parent);
    $items = $this->mockInheritedImageField($subpage);

    $build = $this->formatter->view($items, 'en');

    $this->assertSame([], Element::children($build));
  }

  /**
   * Returns a hero image field configured to inherit from referenced content.
   */
  private function mockInheritedImageField(FieldableEntityInterface $entity): FieldItemListInterface {
    $item = $this->createMock(FieldItemInterface::class);
    $item->method('getValue')->willReturn(['source' => 'inherit']);
    $items = $this->createMock(FieldItemList::class);
    $items->method('getEntity')->willReturn($entity);
    $items->method('isEmpty')->willReturn(FALSE);
    $items->method('get')->with(0)->willReturn($item);
    $items->method('getIterator')->willReturnCallback(fn() => new \ArrayIterator([$item]));
    return $items;
  }

}
