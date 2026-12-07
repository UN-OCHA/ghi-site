<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Global;

use Drupal\Core\Link;
use Drupal\ghi_blocks\Plugin\Block\GlobalPage\Homepages;
use Drupal\ghi_homepage\Entity\Homepage;
use Drupal\node\Entity\NodeType;
use Drupal\page_manager\Entity\Page;
use Drupal\Tests\ghi_blocks\Kernel\PlanBlockKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the year-switchable homepages block plugin.
 */
#[Group('ghi_blocks')]
class HomepagesTest extends PlanBlockKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_homepage', 'page_manager'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    NodeType::create(['type' => 'homepage', 'name' => 'Homepage'])->save();
    $this->createField('node', 'homepage', 'integer', 'field_year', 'Year');

    Homepage::create([
      'type' => 'homepage',
      'title' => 'Global Humanitarian Overview 2027',
      'field_year' => 2027,
      'status' => TRUE,
    ])->save();
  }

  /**
   * Tests the default and configurable internally rendered titles.
   */
  public function testTitle(): void {
    $block = $this->createHomepageBlock();
    $this->assertTrue($block->shouldDisplayTitle());
    $this->assertSame('Operations', $block->getDefaultTitle());
    $this->assertSame('Operations', $block->label());
    $this->assertSame('<h2 class="cd-block-title">Operations</h2>', (string) $block->buildContent()['title_wrapper']['title']['#markup']);

    $block = $this->createHomepageBlock('Current operations');
    $this->assertSame('Current operations', $block->label());
    $this->assertSame('<h2 class="cd-block-title">Current operations</h2>', (string) $block->buildContent()['title_wrapper']['title']['#markup']);
  }

  /**
   * Tests that the selector always highlights the displayed container's year.
   */
  public function testYearSwitcherMatchesDisplayedHomepage(): void {
    $page = Page::create([
      'id' => 'homepage',
      'label' => 'Homepage',
      'path' => '/overview/{year}',
    ]);
    $page->save();

    foreach ([2026 => TRUE, 2028 => FALSE] as $year => $published) {
      Homepage::create([
        'type' => 'homepage',
        'title' => 'Global Humanitarian Overview ' . $year,
        'field_year' => $year,
        'status' => $published,
      ])->save();
    }

    $cases = [
      'configured default before the newest published year' => [2026, NULL, 2026],
      'explicit year overrides the configured default' => [2026, 2027, 2027],
      'unpublished default falls back to the newest published year' => [2028, NULL, 2027],
      'missing default falls back to the newest published year' => [2025, NULL, 2027],
    ];
    foreach ($cases as $message => [$default_year, $requested_year, $expected_year]) {
      $block = $this->createBlockPlugin('global_homepages', ['year' => $default_year]);
      $this->setPrivateProperty($block, 'page', 'homepage');
      if ($requested_year !== NULL) {
        $block->setContextValue('year', $requested_year);
      }

      $build = $block->buildContent();
      $switcher = $build['title_wrapper']['title'][0];
      $this->assertSame($expected_year, (int) $build[0]['#node']->getYear(), $message);
      $this->assertSame($expected_year, (int) $switcher['#current_year'], $message);
      $this->assertSame($expected_year, $switcher['#years'][$expected_year], $message);
      $this->assertArrayNotHasKey(2028, $switcher['#years']);
      foreach ($switcher['#years'] as $year => $option) {
        if ($year !== $expected_year) {
          $this->assertInstanceOf(Link::class, $option, $message);
        }
      }
    }
  }

  /**
   * Creates the block with an optional configured title.
   */
  private function createHomepageBlock(string $label = '<none>'): Homepages {
    return $this->createBlockPlugin('global_homepages', ['year' => 2027], label: $label);
  }

}
