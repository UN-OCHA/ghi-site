<?php

namespace Drupal\Tests\ghi_gho\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\page_manager\Entity\Page;
use Drupal\page_manager\Entity\PageVariant;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests optional homepage changes alongside GHO publication.
 */
#[Group('ghi_gho')]
class GhoHomepagePublicationTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_gho', 'node', 'field', 'page_manager', 'layout_builder'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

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
    FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'field_year', 'type' => 'integer'])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'homepage', 'field_name' => 'field_year'])->save();
    foreach ([2026 => TRUE, 2027 => FALSE] as $year => $published) {
      Node::create(['type' => 'homepage', 'title' => (string) $year, 'field_year' => $year, 'status' => $published])->save();
    }
    GhoYear::create(['year' => 2027])->save();
    Page::create(['id' => 'homepage', 'label' => 'Homepage', 'path' => '/overview/{year}'])->save();
    PageVariant::create([
      'id' => 'homepage_test',
      'label' => 'Homepage',
      'variant' => 'layout_builder',
      'page' => 'homepage',
      'variant_settings' => [
        'sections' => [new Section('layout_onecol', [], [
          new SectionComponent($this->container->get('uuid')->generate(), 'content', [
            'id' => 'global_homepages',
            'hpc' => ['year' => 2026],
          ]),
        ]),
        ],
      ],
    ])->save();
    $this->config('system.site')->set('page.front', '/overview')->save();
    $account = $this->drupalCreateUser([
      'manage gho publication', 'administer pages',
      'administer nodes', 'bypass node access',
    ]);
    $this->drupalLogin($account);
  }

  /**
   * Tests unchecked defaults, paired publication, replacement and audit logs.
   */
  public function testCoordinatedPublication(): void {
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertSession()->checkboxNotChecked('change_homepage_status');
    $this->assertSession()->checkboxNotChecked('make_default');
    $this->submitForm(['make_default' => 1, 'revision_log' => 'Invalid default.'], 'Publish');
    $this->assertSession()->pageTextContains('Publish the homepage container to make this year the frontpage default.');
    $this->assertFalse($this->loadYear()->isPublished());
    $this->submitForm(['make_default' => 0, 'revision_log' => 'GHO only.'], 'Publish');
    $this->assertTrue($this->loadYear()->isPublished());
    $this->assertFalse($this->loadHomepage()->isPublished());
    $this->assertSame(2026, $this->loadDefaultYear());
    $this->assertSession()->elementNotExists('css', '.ghi-gho-summary__homepage');
    $this->drupalGet('/admin/content/gho-years/2027', ['query' => ['view' => 'frontpage']]);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Draft');

    $this->drupalGet('/admin/content/gho-years/2027/unpublish');
    $this->submitForm(['revision_log' => 'Prepare combined launch.'], 'Unpublish');
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->submitForm(['change_homepage_status' => 1, 'make_default' => 1, 'revision_log' => 'Combined launch.'], 'Publish');
    $this->assertTrue($this->loadYear()->isPublished());
    $homepage = $this->loadHomepage();
    $this->assertTrue($homepage->isPublished());
    $this->drupalGet('/admin/content/gho-years/2027', ['query' => ['view' => 'frontpage']]);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Published');
    $this->assertSame('Combined launch.', $homepage->getRevisionLogMessage());
    $this->assertSame(2027, $this->loadDefaultYear());
    $this->assertStringContainsString('Changed the frontpage default year to 2027.', $this->loadYear()->getRevisionLogMessage());

    $this->drupalGet('/admin/content/gho-years/2027/unpublish');
    $this->assertSession()->pageTextContains('The frontpage is configured to default to 2027.');
    $this->assertSession()->pageTextContains('falls back to the latest published container');
    $this->assertSession()->checkboxNotChecked('change_homepage_status');
    $this->assertSession()->fieldValueEquals('replacement_year', '');
    $this->submitForm(['revision_log' => 'Leave homepage choices unchanged.'], 'Unpublish');
    $this->assertFalse($this->loadYear()->isPublished());
    $this->assertTrue($this->loadHomepage()->isPublished());
    $this->assertSame(2027, $this->loadDefaultYear());

    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertSession()->fieldNotExists('make_default');
    $this->submitForm(['revision_log' => 'Republish.'], 'Publish');
    $this->drupalGet('/admin/content/gho-years/2027/unpublish');
    $this->submitForm([
      'change_homepage_status' => 1,
      'replacement_year' => '2026',
      'revision_log' => 'Withdraw combined launch.',
    ], 'Unpublish');
    $this->assertFalse($this->loadYear()->isPublished());
    $this->assertFalse($this->loadHomepage()->isPublished());
    $this->assertSame(2026, $this->loadDefaultYear());
    $this->assertStringContainsString('Unpublished the homepage container.', $this->loadYear()->getRevisionLogMessage());
  }

  /**
   * Tests independent permissions and stale form decisions.
   */
  public function testPermissionsAndConcurrentChanges(): void {
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $homepage = $this->loadHomepage();
    $homepage->setNewRevision(TRUE);
    $homepage->save();
    $this->submitForm(['change_homepage_status' => 1, 'make_default' => 1, 'revision_log' => 'Stale decision.'], 'Publish');
    $this->assertSession()->pageTextContains('The homepage settings have changed.');
    $this->assertFalse($this->loadYear()->isPublished());
    $this->assertSame(2026, $this->loadDefaultYear());

    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $variant = PageVariant::load('homepage_test');
    $components = $variant->getVariantPlugin()->getSections()[0]->getComponents();
    $component = reset($components);
    $configuration = $component->get('configuration');
    $configuration['hpc']['year'] = 2025;
    $component->setConfiguration($configuration);
    $variant->save();
    $this->submitForm(['revision_log' => 'Default changed elsewhere.'], 'Publish');
    $this->assertSession()->pageTextContains('The homepage settings have changed.');
    $this->assertFalse($this->loadYear()->isPublished());

    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $snapshot = $this->getSession()->getPage()->find('css', 'input[name="publication_snapshot"]');
    $snapshot->setValue(str_replace('2025', '2026', $snapshot->getValue()));
    $this->submitForm(['revision_log' => 'Altered confirmation.'], 'Publish');
    $this->assertSession()->pageTextContains('Reload this page before confirming publication.');
    $this->assertFalse($this->loadYear()->isPublished());

    $this->drupalLogin($this->drupalCreateUser(['manage gho publication']));
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertTrue($this->getSession()->getPage()->findField('change_homepage_status')->hasAttribute('disabled'));
    $this->assertTrue($this->getSession()->getPage()->findField('make_default')->hasAttribute('disabled'));
    $this->submitForm(['revision_log' => 'Only permitted GHO action.'], 'Publish');
    $this->assertTrue($this->loadYear()->isPublished());
    $this->assertFalse($this->loadHomepage()->isPublished());
    $this->assertSame(2025, $this->loadDefaultYear());
  }

  /**
   * Tests default-only changes and a year whose homepage does not exist.
   */
  public function testDefaultOnlyAndMissingHomepage(): void {
    $this->loadHomepage()->setPublished()->save();
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertSession()->fieldNotExists('change_homepage_status');
    $this->assertSession()->checkboxNotChecked('make_default');
    $this->submitForm(['make_default' => 1, 'revision_log' => 'Use existing published homepage.'], 'Publish');
    $this->assertSame(2027, $this->loadDefaultYear());
    $this->drupalGet('/admin/content/gho-years/2027/unpublish');
    $this->submitForm(['replacement_year' => '2026', 'revision_log' => 'Change the default only.'], 'Unpublish');
    $this->assertTrue($this->loadHomepage()->isPublished());
    $this->assertSame(2026, $this->loadDefaultYear());

    GhoYear::create(['year' => 2028])->save();
    $this->drupalGet('/admin/content/gho-years/2028', ['query' => ['view' => 'frontpage']]);
    $this->assertSession()->elementTextContains('css', '.ghi-gho-frontpage', 'No unique homepage container was found for 2028.');
    $this->drupalGet('/admin/content/gho-years/2028/publish');
    $this->assertSession()->fieldNotExists('change_homepage_status');
    $this->assertSession()->fieldNotExists('make_default');
    $this->submitForm(['revision_log' => 'GHO without a homepage.'], 'Publish');
    $this->container->get('entity_type.manager')->getStorage('gho_year')->resetCache();
    $this->assertTrue(GhoYear::load(2028)->isPublished());
  }

  /**
   * Tests configured defaults, actual fallback and independent GHO status.
   */
  public function testFrontpageState(): void {
    $url = '/admin/content/gho-years/2027';
    $options = ['query' => ['view' => 'frontpage']];
    $this->drupalGet('/admin/content/gho-years');
    $this->assertSession()->elementTextContains('css', 'thead', 'Homepage container');
    $this->assertSession()->elementsCount('css', 'tbody .ghi-gho-status--draft', 2);
    $this->drupalGet($url, $options);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Draft');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__configured', '2026');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__displayed', '2026');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__operations-year', '2026');
    $this->assertSession()->elementNotExists('css', '.ghi-gho-frontpage__fallback');
    $this->assertSession()->linkNotExists('Edit homepage container');
    $this->assertSession()->linkNotExists('Edit frontpage layout');
    $this->assertSession()->buttonExists('Publish homepage container');
    $this->submitForm([], 'Publish homepage container');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Published');
    $this->assertTrue($this->loadHomepage()->isPublished());
    $this->assertFalse($this->loadYear()->isPublished());
    $this->assertSame(2026, $this->loadDefaultYear());
    $this->drupalGet('/admin/content/gho-years');
    $this->assertSession()->elementTextEquals('css', 'tbody td:nth-child(2) .ghi-gho-status', 'Draft');
    $this->assertSession()->elementTextEquals('css', 'tbody td:nth-child(3) .ghi-gho-status', 'Published');
    $this->drupalGet($url, $options);
    $this->submitForm([], 'Unpublish homepage container');
    $this->assertFalse($this->loadHomepage()->isPublished());
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Draft');

    $homepage = $this->loadHomepage();
    $homepage->setNewRevision(TRUE);
    $homepage->save();
    $this->submitForm([], 'Publish homepage container');
    $this->assertSession()->pageTextContains('The homepage settings have changed.');
    $this->assertFalse($this->loadHomepage()->isPublished());

    $variant = PageVariant::load('homepage_test');
    $components = $variant->getVariantPlugin()->getSections()[0]->getComponents();
    $component = reset($components);
    $configuration = $component->get('configuration');
    $configuration['hpc']['year'] = 2027;
    $component->setConfiguration($configuration);
    $variant->save();
    $this->drupalGet($url, $options);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__configured', '2027');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__displayed', '2026');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__operations-year', '2026');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-frontpage__fallback', 'Using fallback year');

    $this->loadHomepage()->setPublished()->save();
    $this->drupalGet($url, $options);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__displayed', '2027');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__operations-year', '2027');
    $this->assertSession()->elementNotExists('css', '.ghi-gho-frontpage__fallback');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-frontpage__notice', 'GHO 2027 is Draft');
    $this->assertFalse($this->loadYear()->isPublished());

    $this->drupalLogin($this->drupalCreateUser(['manage gho publication']));
    $this->drupalGet($url, $options);
    $this->assertSession()->linkNotExists('Edit homepage container');
    $this->assertSession()->linkNotExists('Edit frontpage layout');
    $this->assertSession()->buttonNotExists('Unpublish homepage container');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__displayed', '2027');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__operations-year', '2027');

    $this->config('system.site')->set('page.front', '/other')->save();
    $this->drupalGet($url, $options);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__configured', 'Unavailable');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__displayed', 'Unavailable');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__operations-year', 'Unavailable');
  }

  /**
   * Loads the current GHO year without a stale entity cache.
   */
  private function loadYear(): GhoYear {
    $this->container->get('entity_type.manager')->getStorage('gho_year')->resetCache();
    return GhoYear::load(2027);
  }

  /**
   * Loads the current homepage without a stale entity cache.
   */
  private function loadHomepage(): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $nodes = $storage->loadByProperties(['type' => 'homepage', 'field_year' => 2027]);
    return reset($nodes);
  }

  /**
   * Loads the saved frontpage default year.
   */
  private function loadDefaultYear(): int {
    $this->container->get('entity_type.manager')->getStorage('page_variant')->resetCache();
    $sections = PageVariant::load('homepage_test')->getVariantPlugin()->getSections();
    $components = $sections[0]->getComponents();
    return (int) reset($components)->get('configuration')['hpc']['year'];
  }

}
