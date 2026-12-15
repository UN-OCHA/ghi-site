<?php

namespace Drupal\Tests\ghi_content\Unit\Controller;

use Drupal\Tests\UnitTestCase;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\ghi_content\Controller\RemoteController;
use Drupal\ghi_content\RemoteContent\HpcContentModule\RemoteArticle;
use Drupal\ghi_content\RemoteContent\HpcContentModule\RemoteDocument;
use Drupal\ghi_content\RemoteSource\RemoteSourceInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests tag display and reference values for remote content suggestions.
 */
#[Group('ghi_content')]
class RemoteAutocompleteTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Tests escaped, deduplicated tags that never enter the selected value.
   */
  #[DataProvider('contentTypes')]
  public function testTaggedSuggestion(string $type, string $class): void {
    $source = $this->createMock(RemoteSourceInterface::class);
    $title = str_repeat('Long title ', 15) . '<script>alert(1)</script>';
    $content = new $class((object) [
      'id' => 42,
      'title' => $title,
      'tags' => ['2027', '<img src=x onerror=alert(1)>', 'GHO'],
      'content_space' => (object) ['tags' => ['GHO']],
    ], $source);
    $source->expects($this->once())
      ->method('search' . ucfirst($type) . 'sByTitle')
      ->with('Long title')
      ->willReturn([$content]);

    $controller = new RemoteController($this->createMock(RemoteSourceManager::class));
    $controller->setStringTranslation($this->getStringTranslationStub());
    $response = $controller->{'autocomplete' . ucfirst($type)}($source, new Request(['q' => 'Long title']));
    $matches = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($title . ' (42)', $matches[0]['value']);
    $this->assertSame($title, $matches[0]['tagify']['title']);
    $this->assertSame('42', $matches[0]['tagify']['value']);
    $this->assertSame(['GHO', '2027', '<img src=x onerror=alert(1)>'], $matches[0]['tagify']['metadata'][0]['values']);
    $this->assertStringContainsString('ghi-autocomplete-suggestion__metadata', $matches[0]['label']);
    $this->assertSame(1, substr_count($matches[0]['label'], 'GHO'));
    $this->assertStringContainsString('&lt;script&gt;', $matches[0]['label']);
    $this->assertStringContainsString('&lt;img', $matches[0]['label']);
    $this->assertStringNotContainsString('<script>', $matches[0]['label']);
    $this->assertStringNotContainsString('<img', $matches[0]['label']);
  }

  /**
   * Tests suggestions without tags and empty searches.
   */
  #[DataProvider('contentTypes')]
  public function testUntaggedSuggestion(string $type, string $class): void {
    $source = $this->createMock(RemoteSourceInterface::class);
    $content = new $class((object) ['id' => 42, 'title' => 'A & B', 'content_space' => NULL], $source);
    $source->expects($this->once())->method('search' . ucfirst($type) . 'sByTitle')->willReturn([$content]);
    $controller = new RemoteController($this->createMock(RemoteSourceManager::class));
    $controller->setStringTranslation($this->getStringTranslationStub());
    $method = 'autocomplete' . ucfirst($type);
    $response = $controller->$method($source, new Request(['q' => 'A']));
    $matches = json_decode($response->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('A & B (42)', $matches[0]['value']);
    $this->assertStringContainsString('A &amp; B', $matches[0]['label']);
    $this->assertStringNotContainsString('ghi-autocomplete-suggestion__metadata', $matches[0]['label']);
    $this->assertSame('[]', $controller->$method($source, new Request())->getContent());
  }

  /**
   * Provides remote content types.
   *
   * @return array
   *   The type and concrete content class for each selector.
   */
  public static function contentTypes(): array {
    return [
      'article' => ['article', RemoteArticle::class],
      'document' => ['document', RemoteDocument::class],
    ];
  }

}
