<?php

namespace Drupal\Tests\ghi_content\Unit\Element;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\ghi_content\Element\RemoteArticleAutocomplete;
use Drupal\ghi_content\Element\RemoteDocumentAutocomplete;
use Drupal\ghi_content\RemoteContent\RemoteArticleInterface;
use Drupal\ghi_content\RemoteContent\RemoteContentInterface;
use Drupal\ghi_content\RemoteContent\RemoteDocumentInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the common article/document transport and title-validation contract.
 */
#[Group('ghi_content')]
class RemoteContentAutocompleteTest extends UnitTestCase {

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
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // FormState's global error flag also affects unrelated form tests.
    (new FormState())->clearErrors();
    parent::tearDown();
  }

  /**
   * Long defaults, selected references and legacy callbacks retain their IDs.
   */
  #[DataProvider('contentTypes')]
  public function testReferenceTransport(string $type, string $class, string $interface): void {
    $content = $this->mockContent($interface, 42, str_repeat('Long title ', 20) . '(draft)');
    $source = $this->createMock(RemoteSourceInterface::class);
    $source->expects($this->once())->method('getContent')->with($type, '42')->willReturn($content);
    $source->expects($this->never())->method('searchArticlesByTitle');
    $source->expects($this->never())->method('searchDocumentsByTitle');
    $this->setRemoteSource($source);
    $plugin = new $class([], 'remote_' . $type . '_autocomplete', []);
    $info = $plugin->getInfo();
    $element = $info + ['#remote_source' => 'test', '#default_value' => $content, '#parents' => ['content']];
    $state = new FormState();
    $reference = $content->getTitle() . ' (42)';
    $this->assertSame($reference, $class::valueCallback($element, FALSE, $state));
    $this->assertSame($reference, $class::valueCallback($element, $reference, $state));
    $this->assertNull($info['#maxlength']);
    $this->assertTrue(is_callable($info['#value_callback']));
    $extract = 'extract' . ucfirst($type) . 'IdFromAutocompleteInput';
    $this->assertSame('42', $class::$extract($reference));
    $element['#value'] = $reference;
    $form = [];
    $validate = 'validateRemote' . ucfirst($type) . 'Autocomplete';
    $class::$validate($element, $state, $form);
    $this->assertSame('42', $state->getValue('content'));
    $process = 'processRemote' . ucfirst($type) . 'Autocomplete';
    $built = $class::$process($element, $state, $form);
    $this->assertSame('ghi_content.remote.autocomplete_' . $type, $built['#autocomplete_route_name']);
    $element['#remote_source'] = NULL;
    $this->assertTrue($class::$process($element, $state, $form)['#disabled']);
  }

  /**
   * Only defaults belonging to the selector's content type are accepted.
   */
  #[DataProvider('contentTypes')]
  public function testWrongDefaultType(string $type, string $class, string $interface): void {
    $other = $interface === RemoteArticleInterface::class ? RemoteDocumentInterface::class : RemoteArticleInterface::class;
    $element = ['#default_value' => $this->mockContent($other, 42, 'Wrong type'), '#process_default_value' => TRUE];
    $this->expectException(\InvalidArgumentException::class);
    $class::valueCallback($element, FALSE, new FormState());
  }

  /**
   * Exact titles win; ambiguous searches use actual IDs in their error hints.
   */
  #[DataProvider('contentTypes')]
  public function testTitleResolution(string $type, string $class, string $interface): void {
    $exact = $this->mockContent($interface, 42, 'Response');
    $other = $this->mockContent($interface, 87, 'Regional Response');
    $cases = [
      [[$other, $exact], '42', NULL],
      [[$other], '87', NULL],
      [[$other, $other], NULL, 'like "Response (87)"'],
      [array_fill(0, 6, $other), NULL, 'like "Response (87)"'],
      [[], NULL, 'There are no'],
    ];
    foreach ($cases as [$items, $expected, $error]) {
      $source = $this->createMock(RemoteSourceInterface::class);
      $source->expects($this->once())->method('search' . ucfirst($type) . 'sByTitle')->with('Response')->willReturn($items);
      $this->setRemoteSource($source);
      $state = new FormState();
      $state->clearErrors();
      $element = ['#remote_source' => 'test', '#value' => 'Response', '#parents' => ['content'], '#title' => 'Content'];
      $form = [];
      $class::validateRemoteContentAutocomplete($element, $state, $form);
      $this->assertSame($expected === NULL ? NULL : (int) $expected, $state->getValue('content'));
      if ($error) {
        $this->assertStringContainsString($error, (string) $state->getError($element));
      }
      else {
        $this->assertFalse($state->hasAnyErrors());
      }
    }
  }

  /**
   * Empty and prevalidated form values do not require a remote lookup.
   */
  #[DataProvider('contentTypes')]
  public function testRebuiltValues(string $type, string $class, string $interface): void {
    foreach (['' => NULL, 'unused' => ['42']] as $input => $expected) {
      $element = ['#parents' => ['content'], '#value' => $input === '' ? '' : $expected];
      $state = new FormState();
      $form = [];
      $class::validateRemoteContentAutocomplete($element, $state, $form);
      $this->assertSame($expected, $state->getValue('content'));
    }
  }

  /**
   * Returns content with a controlled ID and title.
   */
  private function mockContent(string $interface, int $id, string $title): RemoteContentInterface {
    $content = $this->createMock($interface);
    $content->method('getId')->willReturn($id);
    $content->method('getTitle')->willReturn($title);
    return $content;
  }

  /**
   * Makes the supplied mock source available to the form element callbacks.
   */
  private function setRemoteSource(RemoteSourceInterface $source): void {
    $manager = $this->createMock(RemoteSourceManager::class);
    $manager->method('createInstance')->with('test')->willReturn($source);
    \Drupal::getContainer()->set('plugin.manager.remote_source', $manager);
  }

  /**
   * Provides element classes and their required content interfaces.
   */
  public static function contentTypes(): array {
    return [
      ['article', RemoteArticleAutocomplete::class, RemoteArticleInterface::class],
      ['document', RemoteDocumentAutocomplete::class, RemoteDocumentInterface::class],
    ];
  }

}
