<?php

namespace Drupal\Tests\ghi_content\Unit\RemoteSource;

use Drupal\Tests\UnitTestCase;
use Drupal\ghi_content\Plugin\RemoteSource\HpcContentModule;
use Drupal\ghi_content\RemoteResponse\RemoteResponse;
use Drupal\hpc_remote_data_cache\RemoteDataCacheInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests lightweight remote searches with tag metadata.
 */
#[Group('ghi_content')]
class ContentSearchTest extends UnitTestCase {

  /**
   * Generated autocomplete queries bypass the persistent remote-data cache.
   */
  #[DataProvider('contentTypes')]
  public function testSearchUsesRegularCache(string $type): void {
    $response = new RemoteResponse((object) [$type . 'Search' => (object) ['items' => []]], 200);
    $source = $this->getMockBuilder(HpcContentModule::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['getRemoteEndpointUrl', 'cache', 'fetchRemoteGraphQlRequest'])
      ->getMock();
    $source->method('getRemoteEndpointUrl')->willReturn('https://content.example.org/ncms');
    $source->expects($this->once())->method('cache')->willReturn($response);
    $source->expects($this->never())->method('fetchRemoteGraphQlRequest');
    $remote_cache = $this->createMock(RemoteDataCacheInterface::class);
    $remote_cache->method('isEnabled')->willReturn(TRUE);
    $remote_cache->expects($this->never())->method('buildCid');
    $property = new \ReflectionProperty($source, 'remoteDataCache');
    $property->setValue($source, $remote_cache);
    $this->assertSame([], $source->{'search' . ucfirst($type) . 'sByTitle'}('Afghanistan 2026'));
  }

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
        $this->assertStringContainsString($type . 'Search (title:' . json_encode('"quoted"') . ')', $query);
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
   * Requires every word, irrespective of order, with one remote request.
   */
  #[DataProvider('contentTypes')]
  public function testWordMatching(string $type): void {
    $items = [];
    foreach ([
      'Afghanistan Humanitarian Needs and Response Plan 2026',
      'Afghanistan Humanitarian Needs and Response Plan 2025',
      'Pakistan Humanitarian Needs and Response Plan 2026',
    ] as $id => $title) {
      $items[] = (object) ['id' => $id + 1, 'title' => $title];
    }
    $source = $this->getMockBuilder(HpcContentModule::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['query'])
      ->getMock();
    $source->expects($this->exactly(2))->method('query')
      ->with($this->callback(fn ($query) => str_contains($query, $type . 'Search (title:"Afghanistan")')))
      ->willReturn(new RemoteResponse((object) [$type . 'Search' => (object) ['items' => $items]], 200));
    foreach (['Afghanistan 2026', " 2026\tAfghanistan "] as $search) {
      $matches = $source->{'search' . ucfirst($type) . 'sByTitle'}($search);
      $this->assertCount(1, $matches);
      $this->assertSame(1, $matches[0]->getId());
    }
    $this->assertSame([], $source->{'search' . ucfirst($type) . 'sByTitle'}('  '));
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
