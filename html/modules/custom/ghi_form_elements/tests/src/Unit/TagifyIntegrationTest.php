<?php

namespace Drupal\Tests\ghi_form_elements\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_form_elements\Helpers\TagifyIntegration;
use Drupal\node\Entity\Node;
use Drupal\node\NodeTypeInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests reference transport, locked defaults, and inherited tags.
 */
#[Group('ghi_form_elements')]
class TagifyIntegrationTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $term = $this->createMock(TermInterface::class);
    $term->method('id')->willReturn('7');
    $term->method('label')->willReturn('Food, "health"');
    $term->method('getEntityTypeId')->willReturn('taxonomy_term');
    $term->method('access')->willReturn(TRUE);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with('7')->willReturn($term);
    $storage->method('loadMultiple')->with(['7'])->willReturn(['7' => $term]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('taxonomy_term')->willReturn($storage);
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->willReturnArgument(0);
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $manager);
    $container->set('entity.repository', $repository);
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Locked fields keep core transport and their original validation callback.
   */
  public function testLockedInitialReference(): void {
    $element = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'taxonomy_term',
      '#value' => '"Food, ""health"" (7)"',
      '#disabled' => TRUE,
      '#element_validate' => ['original_validator'],
      '#attributes' => ['class' => ['form-autocomplete', 'custom-class']],
    ];
    $built = TagifyIntegration::afterBuild($element, new FormState());
    $settings = json_decode($built['#attributes']['data-ghi-tagify'], TRUE);
    $this->assertSame($element['#value'], $built['#value']);
    $this->assertTrue($built['#disabled']);
    $this->assertSame($element['#element_validate'], $built['#element_validate']);
    $this->assertSame(['custom-class'], $built['#attributes']['class']);
    $this->assertSame('Food, "health"', $settings['items'][0]['title']);
    $this->assertSame('7', $settings['items'][0]['entity_id']);
    $this->assertSame($element['#value'], $settings['items'][0]['reference']);
    $this->assertSame('core', $settings['transport']);
    $this->assertFalse($settings['multiple']);
    $this->assertNull($settings['replacement']);
  }

  /**
   * Replacement controls require explicit opt-in on a remote field.
   */
  public function testReplacementOptIn(): void {
    $element = [
      '#type' => 'remote_article_autocomplete',
      '#remote_source' => 'test',
      '#value' => '',
    ];
    $built = TagifyIntegration::afterBuild($element, new FormState());
    $this->assertNull(json_decode($built['#attributes']['data-ghi-tagify'], TRUE)['replacement']);
    foreach (['article', 'document'] as $type) {
      $element['#type'] = 'remote_' . $type . '_autocomplete';
      $element['#ghi_tagify_replacement'] = ['confirm' => 'select'];
      $built = TagifyIntegration::afterBuild($element, new FormState());
      $settings = json_decode($built['#attributes']['data-ghi-tagify'], TRUE)['replacement'];
      $this->assertSame('select', $settings['confirm']);
      $this->assertSame('Replace ' . $type, $settings['replaceLabel']);
    }
  }

  /**
   * Rebuilding malformed JSON cannot trust client labels or crash rendering.
   */
  public function testJsonRebuild(): void {
    $element = [
      '#type' => 'entity_autocomplete_tagify',
      '#target_type' => 'taxonomy_term',
      '#cardinality' => -1,
      '#value' => json_encode([
        ['entity_id' => '7', 'value' => '7', 'title' => 'Forged title'],
        ['value' => ['invalid']],
        ['entity_id' => ['invalid']],
        ['value' => '<script>New tag</script>'],
      ]),
      '#autocreate' => TRUE,
    ];
    $built = TagifyIntegration::afterBuild($element, new FormState());
    $settings = json_decode($built['#attributes']['data-ghi-tagify'], TRUE);
    $this->assertCount(2, $settings['items']);
    $this->assertSame('Food, "health"', $settings['items'][0]['title']);
    $this->assertSame('<script>New tag</script>', $settings['items'][1]['title']);
    $this->assertTrue($settings['create']);
    $this->assertTrue($settings['multiple']);
    $this->assertSame($element['#value'], $built['#value']);
  }

  /**
   * Fixed tags survive forged removals without discarding additional tags.
   */
  public function testFixedTags(): void {
    $element = ['#parents' => ['tags'], '#ghi_tagify_fixed_ids' => ['7', '8']];
    $state = (new FormState())->setValue('tags', [['target_id' => '9'], ['target_id' => '7']]);
    TagifyIntegration::validateFixedTags($element, $state);
    $this->assertSame(['9', '7', '8'], array_column($state->getValue('tags'), 'target_id'));
  }

  /**
   * Existing JSON filter URLs are normalized into quoted core references.
   */
  public function testLegacyFilter(): void {
    $element = ['#target_type' => 'taxonomy_term'];
    $value = TagifyIntegration::exposedFilterValueCallback($element, '[{"entity_id":"7","label":"Forged title"}]', new FormState());
    $this->assertSame('"Food, ""health"" (7)"', $value);
  }

  /**
   * Type context is useful for mixed selectors and omitted for a fixed bundle.
   */
  public function testBundleContext(): void {
    $type = $this->createMock(NodeTypeInterface::class);
    $type->method('label')->willReturn('Section');
    $node = $this->createMock(Node::class);
    $node->method('id')->willReturn('9');
    $node->method('label')->willReturn('Response Plan');
    $node->method('getEntityTypeId')->willReturn('node');
    $node->method('access')->willReturn(TRUE);
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('__get')->with('type')->willReturn((object) ['entity' => $type]);
    $this->assertSame([], TagifyIntegration::entityItem($node, FALSE)['metadata']);
    $this->assertSame(['Section'], TagifyIntegration::entityItem($node)['metadata'][0]['values']);
  }

  /**
   * Content-space dropdowns keep their native UI and select validation.
   */
  public function testContentSpaceRemainsNative(): void {
    $element = [
      '#type' => 'select',
      '#options' => [
        'All' => new TranslatableMarkup('- Any -'),
        7 => new TranslatableMarkup('Global'),
        8 => new TranslatableMarkup('Country office'),
      ],
      '#value' => '7',
    ];
    $built = TagifyIntegration::afterBuild($element, new FormState());
    $this->assertSame($element, $built);
  }

  /**
   * Free-form link elements must retain their native UI and validation.
   */
  public function testLinkRemainsUnchanged(): void {
    $element = ['#type' => 'entity_autocomplete', '#target_type' => 'node', '#link_type' => 17];
    $this->assertSame($element, TagifyIntegration::afterBuild($element, new FormState()));
  }

}
