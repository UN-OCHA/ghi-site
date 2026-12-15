<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Global;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_homepage\Entity\Homepage;
use Drupal\ghi_sections\Plugin\Block\SectionsByTerm;
use Drupal\layout_builder\Section;
use Drupal\node\Entity\NodeType;
use Drupal\page_manager\Entity\Page;
use Drupal\page_manager\Entity\PageVariant;
use Drupal\Tests\ghi_blocks\Kernel\PlanBlockKernelTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests frontpage/menu alignment with persistent anonymous render caching.
 */
#[Group('ghi_blocks')]
class OperationsMenuYearTest extends PlanBlockKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_homepage', 'ghi_subpages', 'page_manager', 'ctools'];

  /**
   * {@inheritdoc}
   */
  protected static $configSchemaCheckerExclusions = ['page_manager.page_variant.homepage_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    NodeType::create(['type' => 'custom_subpage', 'name' => 'Custom subpage'])->save();
    $this->createEntityReferenceField('node', 'custom_subpage', 'field_entity_reference', 'Section', 'node');
    NodeType::create(['type' => 'homepage', 'name' => 'Homepage'])->save();
    $this->createField('node', 'homepage', 'integer', 'field_year', 'Year');
    foreach ([2026 => TRUE, 2027 => FALSE] as $year => $published) {
      Homepage::create([
        'type' => 'homepage',
        'title' => (string) $year,
        'field_year' => $year,
        'status' => $published,
      ])->save();
    }
    $vocabulary = $this->createVocabulary(['vid' => 'operations_category']);
    $term = $this->createTerm($vocabulary, ['name' => 'Response plans']);
    $this->createEntityReferenceField('base_object', 'plan', 'field_operations_category', 'Operations category', 'taxonomy_term', 'default', [
      'target_bundles' => ['operations_category'],
    ]);
    foreach ([2026, 2027, 2028] as $year) {
      $plan = $this->createPlanBaseObject([
        'name' => 'Operation ' . $year,
        'field_year' => $year,
        'field_operations_category' => $term,
      ]);
      $this->createSection(['title' => 'Operation ' . $year, 'field_base_object' => $plan, 'status' => TRUE]);
      if ($year === 2027) {
        $plan = $this->createPlanBaseObject([
          'name' => 'Unpublished operation',
          'field_year' => $year,
          'field_operations_category' => $term,
        ]);
        $this->createSection(['title' => 'Unpublished operation', 'field_base_object' => $plan, 'status' => FALSE]);
      }
    }
    Page::create(['id' => 'homepage', 'label' => 'Homepage', 'path' => '/overview/{year}'])->save();
    PageVariant::create([
      'id' => 'homepage_test',
      'label' => 'Homepage',
      'variant' => 'layout_builder',
      'page' => 'homepage',
      'variant_settings' => [
        'sections' => [new Section('layout_onecol', [], [$this->createSectionComponent('global_homepages', ['year' => 2027])])],
      ],
    ])->save();
    $this->config('system.site')->set('page.front', '/overview')->save();
    $anonymous = Role::load('anonymous') ?? Role::create(['id' => 'anonymous', 'label' => 'Anonymous']);
    $anonymous->grantPermission('access content')->save();
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests publication, withdrawal, re-publication and saved-default changes.
   */
  public function testPublicationTransitions(): void {
    $this->assertMenuYear(2026);
    $gho = GhoYear::create(['year' => 2027, 'status' => TRUE]);
    $gho->save();
    $this->assertMenuYear(2026);

    $homepage = $this->loadHomepage(2027);
    $homepage->setPublished()->save();
    $this->assertMenuYear(2027);
    $homepage->setUnpublished()->save();
    $this->assertMenuYear(2026);
    $homepage->setPublished()->save();
    $this->assertMenuYear(2027);

    // Neither a newer GHO without a homepage nor a GHO-only withdrawal changes
    // the frontpage default or publishes any plan section.
    GhoYear::create(['year' => 2028, 'status' => TRUE])->save();
    $gho->setUnpublished()->save();
    $this->assertMenuYear(2027);
    $this->saveDefaultYear(2026);
    $this->assertMenuYear(2026);
    $this->saveDefaultYear(0);
    $this->assertMenuYear(2027);

    $this->loadHomepage(2026)->setUnpublished()->save();
    $homepage->setUnpublished()->save();
    $this->assertMenuYear(NULL);
    $homepage->setPublished()->save();
    $this->assertMenuYear(2027);
  }

  /**
   * Tests denied sections, access variation and empty menu invalidation.
   */
  public function testSectionVisibilityAndEmptyCache(): void {
    $this->loadHomepage(2027)->setPublished()->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $sections = $storage->loadByProperties(['type' => 'section', 'status' => TRUE]);
    foreach ($sections as $section) {
      $section->setUnpublished()->save();
    }
    $this->assertStringNotContainsString('Operation 2027', $this->renderMenu());

    $editor = $this->createUser(['bypass node access']);
    $this->container->get('current_user')->setAccount($editor);
    $this->assertStringContainsString('Operation 2027', $this->renderMenu());
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertStringNotContainsString('Operation 2027', $this->renderMenu());

    foreach ($sections as $section) {
      $section->setPublished()->save();
    }
    $this->assertMenuYear(2027);
    $this->assertStringNotContainsString('Unpublished operation', $this->renderMenu());
  }

  /**
   * Tests independent section lists and an absent frontpage integration.
   */
  public function testIndependentConfiguration(): void {
    $this->loadHomepage(2027)->setPublished()->save();
    $block = $this->createMenuBlock(['reference_field' => 'field_plan_type', 'vocabulary_id' => 'plan_type']);
    $this->assertSame('2025 Operations', $block->label());
    $this->assertMenuYear(2027);
    $this->config('system.site')->set('page.front', '/other')->save();
    $this->assertSame('2025 Operations', $this->createMenuBlock()->label());
  }

  /**
   * Checks both the label and links, then repeats against the render cache.
   */
  private function assertMenuYear(?int $year): void {
    $this->assertSame($year, $this->container->get('ghi_gho.homepage_publication')->getEffectiveYear());
    for ($request = 0; $request < 2; $request++) {
      $html = $this->renderMenu();
      foreach ([2026, 2027, 2028] as $candidate) {
        if ($candidate === $year) {
          $this->assertStringContainsString($year . ' Operations', $html);
          $this->assertStringContainsString('Operation ' . $year, $html);
        }
        else {
          $this->assertStringNotContainsString('Operation ' . $candidate, $html);
        }
      }
      $this->assertStringNotContainsString('Unpublished operation', $html);
    }
  }

  /**
   * Renders the menu in a persistently cached parent, as in the header.
   */
  private function renderMenu(): string {
    // Each render represents a new request. Keep the render cache, but discard
    // request-local access decisions made before a section's status changed.
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $block = $this->createMenuBlock();
    $build = [
      '#type' => 'container',
      '#cache' => ['keys' => ['operations_menu_test']],
      'label' => ['#plain_text' => $block->label()],
      'menu' => $block->build(),
    ];
    $root = ['header' => $build];
    $html = (string) $this->container->get('renderer')->renderInIsolation($root);
    $cached = $root['header'];
    // On a cache hit Drupal replaces the element with cached markup, which
    // deliberately does not retain the lookup keys.
    $cached['#cache']['keys'] = $build['#cache']['keys'];
    $this->assertNotFalse($this->container->get('render_cache')->get($cached), 'The menu was stored in render cache.');
    return $html;
  }

  /**
   * Creates the Operations block with a deliberately obsolete saved year.
   */
  private function createMenuBlock(array $overrides = []): SectionsByTerm {
    return $this->container->get('plugin.manager.block')->createInstance('sections_by_term', $overrides + [
      'bundle' => 'plan',
      'reference_field' => 'field_operations_category',
      'vocabulary_id' => 'operations_category',
      'year' => 2025,
      'label' => '{year} Operations',
      'label_display' => TRUE,
    ]);
  }

  /**
   * Loads the unique homepage for the requested year.
   */
  private function loadHomepage(int $year): Homepage {
    $nodes = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties([
      'type' => 'homepage',
      'field_year' => $year,
    ]);
    return reset($nodes);
  }

  /**
   * Saves the default through the real Page Manager layout configuration.
   */
  private function saveDefaultYear(int $year): void {
    $variant = PageVariant::load('homepage_test');
    $components = $variant->getVariantPlugin()->getSection(0)->getComponents();
    $component = reset($components);
    $configuration = $component->get('configuration');
    $configuration['hpc']['year'] = $year;
    $component->setConfiguration($configuration);
    $variant->save();
  }

}
