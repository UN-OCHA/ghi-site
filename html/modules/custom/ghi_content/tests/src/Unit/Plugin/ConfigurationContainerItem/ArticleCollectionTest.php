<?php

namespace Drupal\Tests\ghi_content\Unit\Plugin\ConfigurationContainerItem;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Url;
use Drupal\ghi_content\ContentManager\ArticleManager;
use Drupal\ghi_content\Entity\Article;
use Drupal\ghi_content\Plugin\ConfigurationContainerItem\ArticleCollection;
use Drupal\Tests\hpc_api\Unit\ContainerUnitTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests article collection cache dependencies without unnecessary remote loads.
 */
#[Group('ghi_content')]
class ArticleCollectionTest extends ContainerUnitTestBase {

  /**
   * Tests that membership cache tags require no article lookup.
   */
  public function testMembershipCacheTagsDoNotLoadArticles(): void {
    $article_manager = $this->createMock(ArticleManager::class);
    $article_manager->expects($this->never())->method('loadNodesForTags');
    $plugin = $this->createPlugin($article_manager);

    $this->assertSame(['node_list:article'], $plugin->getCacheTags());
  }

  /**
   * Tests that only displayed articles contribute remote cache dependencies.
   */
  #[DataProvider('displayedArticlesProvider')]
  public function testDisplayedArticleCacheTags(array $display, array $selected_ids): void {
    $articles = [];
    $expected_tags = ['node_list:article'];
    foreach ([1, 2, 3] as $id) {
      $article = $this->createMock(Article::class);
      $selected = in_array($id, $selected_ids, TRUE);
      $tags = ['node:' . $id, 'hpc_content_module:article:' . $id, 'hpc_content_module:document:' . $id];
      $article->expects($selected ? $this->once() : $this->never())
        ->method('getCacheTags')->willReturn($tags);
      $articles[$id] = $article;
      if ($selected) {
        $expected_tags = array_merge($expected_tags, $tags);
      }
    }
    $article_manager = $this->createMock(ArticleManager::class);
    $article_manager->expects($this->once())->method('loadNodesForTags')
      ->with([7 => 7], NULL, 'AND', NULL, TRUE)->willReturn($articles);
    $plugin = $this->createPlugin($article_manager, $display);

    $build = $plugin->getRenderArray();

    $this->assertSame($selected_ids, array_keys($build['#articles']));
    $this->assertEqualsCanonicalizing($expected_tags, $build['#cache']['tags']);
  }

  /**
   * Tests that compact mode retains manual order, highlights and cache tags.
   */
  public function testCompactSelection(): void {
    $container = \Drupal::getContainer();
    $container->set('cache_contexts_manager', new CacheContextsManager($container, ['url.path']));
    $articles = [];
    foreach ([1, 2, 3] as $id) {
      $article = $this->createMock(Article::class);
      $article->method('id')->willReturn($id);
      $article->method('label')->willReturn("Article $id");
      $article->method('getCacheTags')->willReturn(["node:$id"]);
      $article->method('getCacheContexts')->willReturn(['url.path']);
      $article->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
      $article->method('toUrl')->willReturn(Url::fromRoute('entity.node.canonical', ['node' => $id]));
      $article->method('getCreatedTime')->willReturn(1707177600);
      $article->expects($this->never())->method('getImage');
      $articles[$id] = $article;
    }

    $manager = $this->createMock(ArticleManager::class);
    $manager->method('loadNodesForTags')->willReturn($articles);
    $plugin = $this->createPlugin($manager, [
      'cards' => [
        'populate' => 'manual',
        'select' => ['order' => [3, 2, 1], 'selected' => [1, 3], 'featured' => [3]],
      ],
    ]);
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->willReturnArgument(0);
    $formatter = $this->createMock(DateFormatterInterface::class);
    $formatter->method('format')->willReturn('06 Feb 2024');
    $container->set('entity.repository', $repository);
    $container->set('date.formatter', $formatter);

    $build = $plugin->getRenderArray();
    $this->assertSame('article_collection_cards', $build['#theme']);
    $this->assertSame([3, 1], array_keys($build['#articles']));
    $this->assertEqualsCanonicalizing(['node_list:article', 'node:3', 'node:1'], $build['#cache']['tags']);

    require_once dirname(__DIR__, 5) . '/ghi_content.theme.inc';
    $variables = [
      'articles' => $build['#articles'],
      'options' => $build['#options'],
      'theme_hook_original' => 'article_collection_cards__compact',
      'context' => ['show_thumbnails' => FALSE],
    ];
    ghi_content_preprocess_article_collection_cards($variables);
    $items = $variables['items'];
    $this->assertCount(2, $items);
    $this->assertSame(['url.path'], $items[0]['heading']['#cache']['contexts']);
    $this->assertSame('Article 3', $items[0]['heading']['#title']);
    $this->assertTrue($items[0]['featured']);
    $this->assertSame('Article 1', $items[1]['heading']['#title']);
    $this->assertFalse($items[1]['featured']);
  }

  /**
   * Provides automatic cards, manually ordered cards, and table display.
   */
  public static function displayedArticlesProvider(): array {
    return [
      'automatic cards' => [['cards' => ['count' => 1]], [1]],
      'manual cards' => [
        ['cards' => ['populate' => 'manual', 'select' => ['selected' => [3, 1], 'order' => [3, 2, 1]]]],
        [3, 1],
      ],
      'table' => [['type' => 'table'], [1, 2, 3]],
    ];
  }

  /**
   * Creates a configured collection with a supplied article manager.
   */
  private function createPlugin(ArticleManager $article_manager, array $display = []): ArticleCollection {
    $plugin = new ArticleCollection([], 'article_collection', []);
    $property = new \ReflectionProperty($plugin, 'articleManager');
    $property->setValue($plugin, $article_manager);
    $plugin->setStringTranslation($this->getStringTranslationStub());
    $plugin->setContext(['section' => NULL]);
    $plugin->setConfig([
      'article_selection_form' => ['tags' => ['tag_ids' => [7]]],
      'display_form' => $display,
    ]);
    return $plugin;
  }

}
