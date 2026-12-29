<?php

namespace Drupal\Tests\ghi_content\Unit\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\Cache;
use Drupal\ghi_content\Entity\Article;
use Drupal\ghi_content\Plugin\Block\RelatedArticles;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests related article dependencies before the block content is cached.
 */
#[Group('ghi_content')]
class RelatedArticlesTest extends UnitTestCase {

  /**
   * Tests visible, hidden and subsequently published article dependencies.
   */
  public function testArticleCacheDependencies(): void {
    $visible = $this->createMock(Article::class);
    $visible->method('access')->with('view', NULL, TRUE)->willReturn(AccessResult::allowed());
    $visible->method('getCacheTags')->willReturn(['node:1', 'hpc_content_module:document:2']);
    $visible->method('getCacheContexts')->willReturn([]);
    $visible->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $hidden = $this->createMock(Article::class);
    $hidden->method('access')->with('view', NULL, TRUE)->willReturn(AccessResult::forbidden()->addCacheTags(['access:3']));
    $hidden->method('getCacheTagsToInvalidate')->willReturn(['node:3']);
    $hidden->expects($this->never())->method('getCacheTags');

    $block = $this->getMockBuilder(RelatedArticles::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['isIndexingRequest', 'getArticles', 'getBlockConfig', 'label'])
      ->getMock();
    $block->method('isIndexingRequest')->willReturn(FALSE);
    $articles = [1 => $visible, 3 => $hidden];
    $block->method('getArticles')->willReturn($articles, $articles, [3 => $hidden]);
    $block->method('getBlockConfig')->willReturn([], ['display' => ['display_style' => 'stacked']]);

    $original = $block->buildContent();
    $this->assertSame('related_articles_cards', $original['#theme']);
    $this->assertSame([1 => $visible], $original['#articles']);
    $this->assertEqualsCanonicalizing(['node:1', 'hpc_content_module:document:2', 'node:3', 'access:3'], $original['#cache']['tags']);

    $compact = $block->buildContent();
    $this->assertSame('related_articles_cards__compact', $compact['#theme']);
    $this->assertSame($original['#articles'], $compact['#articles']);
    $this->assertSame($original['#cache'], $compact['#cache']);

    $empty = $block->buildContent();
    $this->assertSame(['#cache'], array_keys($empty));
    $this->assertEqualsCanonicalizing(['node:3', 'access:3'], $empty['#cache']['tags']);
  }

}
