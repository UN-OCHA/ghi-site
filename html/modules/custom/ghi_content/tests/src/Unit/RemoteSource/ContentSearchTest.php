<?php

namespace Drupal\Tests\ghi_content\Unit\RemoteSource;

use Drupal\Tests\UnitTestCase;
use Drupal\ghi_content\Plugin\RemoteSource\HpcContentModule;
use Drupal\ghi_content\RemoteResponse\RemoteResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests lightweight remote searches with tag metadata.
 */
#[Group('ghi_content')]
class ContentSearchTest extends UnitTestCase {

  /**
   * Tests that searches fetch suggestion metadata without individual lookups.
   */
  #[DataProvider('contentTypes')]
  public function testSearchIncludesTags(string $type): void {
    $item = (object) [
      'id' => 42,
      'title' => 'A "quoted" title',
      'tags' => ['2027'],
      'content_space' => (object) ['tags' => ['GHO']],
    ];
    $data = (object) [$type . 'Search' => (object) ['items' => [$item]]];
    $source = $this->getMockBuilder(HpcContentModule::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['query', 'getArticle', 'getDocument'])
      ->getMock();
    $source->expects($this->never())->method('getArticle');
    $source->expects($this->never())->method('getDocument');
    $source->expects($this->once())->method('query')
      ->with($this->callback(function (string $query) use ($type): bool {
        $this->assertStringContainsString($type . 'Search (title:"A \\"quoted\\" title")', $query);
        $this->assertStringContainsString('items {id title tags content_space {tags}}', $query);
        $this->assertStringNotContainsString('rendered', $query);
        return TRUE;
      }))
      ->willReturn(new RemoteResponse($data, 200));
    $results = $source->{'search' . ucfirst($type) . 'sByTitle'}('A "quoted" title');
    $this->assertCount(1, $results);
    $this->assertSame(42, $results[0]->getId());
    $this->assertSame(['2027'], $results[0]->getContentTags());
    $this->assertSame(['GHO'], $results[0]->getContentSpaceTags());
  }

  /**
   * Provides content search types.
   *
   * @return array
   *   The types using the shared search query.
   */
  public static function contentTypes(): array {
    return [['article'], ['document']];
  }

}
