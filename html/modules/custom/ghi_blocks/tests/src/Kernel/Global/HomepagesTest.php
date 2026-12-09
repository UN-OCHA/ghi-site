<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Global;

use Drupal\Core\Link;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ghi_blocks\Plugin\Block\GlobalPage\Homepages;
use Drupal\ghi_homepage\Entity\Homepage;
use Drupal\hpc_common\Helpers\BlockHelper;
use Drupal\layout_builder\Section;
use Drupal\node\Entity\NodeType;
use Drupal\page_manager\Entity\Page;
use Drupal\page_manager\Entity\PageVariant;
use Drupal\Tests\ghi_blocks\Kernel\PlanBlockKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the year-switchable homepages block plugin.
 */
#[Group('ghi_blocks')]
class HomepagesTest extends PlanBlockKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_homepage', 'page_manager', 'ctools'];

  /**
   * {@inheritdoc}
   */
  protected static $configSchemaCheckerExclusions = [
    // Existing HPC block settings have no configuration schema.
    'page_manager.page_variant.homepage_test',
  ];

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
   * Tests publication changes invalidate the cached list of selectable years.
   */
  public function testPublishedYearsInvalidateCachedContent(): void {
    Page::create(['id' => 'homepage', 'label' => 'Homepage', 'path' => '/overview/{year}'])->save();
    $this->config('hpc_api.settings')->set('cache_lifetime', 3600)->save();
    $block = $this->createHomepageBlock();
    $block->setCurrentUri('/overview');
    $this->setPrivateProperty($block, 'page', 'homepage');
    $build = $block->doBuildContent();
    $this->assertArrayNotHasKey(2028, $build['title_wrapper']['title'][0]['#years']);
    $parts = $this->callPrivateMethod($block, 'getContentCacheKeyParts');
    $key = $block->getCacheKey($parts, NULL, 'doBuildContent');
    $cache = $this->container->get('cache.default');
    $this->assertNotFalse($cache->get($key));

    $homepage = Homepage::create([
      'type' => 'homepage',
      'title' => '2028',
      'field_year' => 2028,
      'status' => TRUE,
    ]);
    $homepage->save();
    $this->assertTrue($cache->get($key) === FALSE);

    // Simulate another request, retaining the persistent content cache.
    drupal_static_reset(Homepages::class . '::cache');
    $build = $block->doBuildContent();
    $this->assertArrayHasKey(2028, $build['title_wrapper']['title'][0]['#years']);
    $this->assertSame(2027, (int) $build['title_wrapper']['title'][0]['#current_year']);

    $homepage->setUnpublished()->save();
    $this->assertTrue($cache->get($key) === FALSE);
    drupal_static_reset(Homepages::class . '::cache');
    $build = $block->doBuildContent();
    $this->assertArrayNotHasKey(2028, $build['title_wrapper']['title'][0]['#years']);
  }

  /**
   * Tests saving the homepage layout invalidates cached block output.
   */
  public function testLayoutSaveInvalidatesCachedContent(): void {
    Page::create(['id' => 'homepage', 'label' => 'Homepage', 'path' => '/overview/{year}'])->save();
    $variant = PageVariant::create([
      'id' => 'homepage_test',
      'label' => 'Homepage',
      'variant' => 'layout_builder',
      'page' => 'homepage',
    ]);
    $variant->save();
    $this->config('hpc_api.settings')->set('cache_lifetime', 3600)->save();
    $block = $this->createHomepageBlock();
    $block->setCurrentUri('/overview');
    $this->setPrivateProperty($block, 'page', 'homepage');
    $block->doBuildContent();
    $parts = $this->callPrivateMethod($block, 'getContentCacheKeyParts');
    $key = $block->getCacheKey($parts, NULL, 'doBuildContent');
    $cache = $this->container->get('cache.default');
    $this->assertNotFalse($cache->get($key));

    $variant->save();
    $this->assertTrue($cache->get($key) === FALSE);
  }

  /**
   * Tests saved defaults and explicit years for anonymous and logged-in users.
   */
  public function testSavedDefaultsAndRequestedYears(): void {
    Page::create([
      'id' => 'homepage',
      'label' => 'Homepage',
      'path' => '/overview/{year}',
      'parameters' => ['year' => ['type' => 'integer', 'optional' => TRUE]],
    ])->save();
    foreach ([2025, 2026] as $year) {
      Homepage::create([
        'type' => 'homepage',
        'title' => (string) $year,
        'field_year' => $year,
        'status' => TRUE,
      ])->save();
    }
    $component = $this->createSectionComponent('global_homepages', ['year' => 2026]);
    $variant = PageVariant::create([
      'id' => 'homepage_test',
      'label' => 'Homepage',
      'variant' => 'layout_builder',
      'page' => 'homepage',
      'variant_settings' => [
        'sections' => [new Section('layout_onecol', [], [$component])],
      ],
    ]);
    $variant->save();
    $this->container->get('router.builder')->rebuild();
    $this->config('hpc_api.settings')->set('cache_lifetime', 3600)->save();

    $current_user = $this->container->get('current_user');
    $editor = $current_user->getAccount();
    $request_stack = $this->container->get('request_stack');
    try {
      foreach ([2026, 2025, 2026, 2027] as $default_year) {
        $saved_component = $variant->getVariantPlugin()->getSection(0)->getComponent($component->getUuid());
        $configuration = $saved_component->get('configuration');
        $configuration['hpc']['year'] = $default_year;
        $saved_component->setConfiguration($configuration);
        $variant->save();
        drupal_static_reset(Homepages::class . '::cache');

        foreach ([new AnonymousUserSession(), $editor] as $account) {
          $current_user->setAccount($account);
          foreach (['/overview' => $default_year, '/overview/2025' => 2025, '/overview/2027' => 2027] as $uri => $expected_year) {
            // AJAX callbacks resolve the target page through current_uri.
            $request_stack->push(Request::create('/load-block/global_homepages/' . $component->getUuid() . '?current_uri=' . rawurlencode($uri), 'POST'));
            try {
              $block = BlockHelper::getBlockInstance($uri, 'global_homepages', $component->getUuid());
              $this->assertInstanceOf(Homepages::class, $block);
              $this->assertSame($default_year, $block->getBlockConfig()['year']);
              $build = $block->doBuildContent();
              $switcher = $build['title_wrapper']['title'][0];
              $this->assertSame($expected_year, (int) $build[0]['#node']->getYear());
              $this->assertSame($expected_year, (int) $switcher['#current_year']);
              $this->assertSame([2027, 2026, 2025], array_keys($switcher['#years']));
            }
            finally {
              $request_stack->pop();
            }
          }
        }
      }
    }
    finally {
      $current_user->setAccount($editor);
    }
  }

  /**
   * Creates the block with an optional configured title.
   */
  private function createHomepageBlock(string $label = '<none>'): Homepages {
    return $this->createBlockPlugin('global_homepages', ['year' => 2027], label: $label);
  }

}
