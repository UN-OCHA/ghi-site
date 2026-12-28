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
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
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
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Frontpage default year 2027');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2027.');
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
    $this->saveDefaultYear(2025);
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
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status--danger', '2025');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing 2026 because no published homepage is available for 2025.');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'You do not have permission to make this year the frontpage default.');
    $this->submitForm(['revision_log' => 'Only permitted GHO action.'], 'Publish');
    $this->assertTrue($this->loadYear()->isPublished());
    $this->assertFalse($this->loadHomepage()->isPublished());
    $this->assertSame(2025, $this->loadDefaultYear());
  }

  /**
   * Tests that only changes affecting the selected fallback require review.
   */
  public function testConcurrentFallbackChanges(): void {
    $this->loadYear()->setPublished()->save();
    $this->loadHomepage()->setPublished()->save();
    $this->saveDefaultYear(2027);
    $url = '/admin/content/gho-years/2027/unpublish';
    $this->drupalGet($url);
    $this->submitForm(['change_homepage_status' => 1], 'Unpublish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will show 2026.');

    // Another editor withdraws the only fallback while the form is open.
    $this->loadHomepage(2026)->setUnpublished()->save();
    $this->submitForm(['revision_log' => 'Withdraw both.'], 'Unpublish');
    $this->assertSession()->pageTextContains('The homepage settings have changed.');
    $this->assertTrue($this->loadYear()->isPublished());
    $this->assertTrue($this->loadHomepage()->isPublished());
    $this->assertSame(2027, $this->loadDefaultYear());

    // The chosen replacement may also disappear while the editor intends
    // to leave the current homepage published.
    $this->loadHomepage(2026)->setPublished()->save();
    $this->drupalGet($url);
    $this->loadHomepage(2026)->setUnpublished()->save();
    $this->submitForm(['replacement_year' => '2026', 'revision_log' => 'Change the default.'], 'Unpublish');
    $this->assertSession()->pageTextContains('The homepage settings have changed.');
    $this->assertTrue($this->loadYear()->isPublished());
    $this->assertSame(2027, $this->loadDefaultYear());

    // A GHO-only withdrawal leaves the 2027 homepage in place, so changes
    // to other years do not invalidate this decision.
    $this->drupalGet($url);
    $this->loadHomepage(2026)->setPublished()->save();
    $this->submitForm(['revision_log' => 'Withdraw the GHO only.'], 'Unpublish');
    $this->assertFalse($this->loadYear()->isPublished());
    $this->assertTrue($this->loadHomepage()->isPublished());

    // Publishing a newer homepage can also change the automatic fallback
    // when the editor leaves all homepage options unchecked.
    $this->loadHomepage()->setUnpublished()->save();
    $url = '/admin/content/gho-years/2027/publish';
    $this->drupalGet($url);
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__outcome', 'will stay on 2026.');
    Node::create(['type' => 'homepage', 'title' => '2028', 'field_year' => 2028, 'status' => TRUE])->save();
    $this->submitForm(['revision_log' => 'Publish the GHO only.'], 'Publish');
    $this->assertSession()->pageTextContains('The homepage settings have changed.');
    $this->assertFalse($this->loadYear()->isPublished());

    $this->drupalGet($url);
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__outcome', 'will stay on 2028.');
    $this->submitForm(['revision_log' => 'Reviewed the new fallback.'], 'Publish');
    $this->assertTrue($this->loadYear()->isPublished());
    $this->assertFalse($this->loadHomepage()->isPublished());
  }

  /**
   * Tests default-only changes and a year whose homepage does not exist.
   */
  public function testDefaultOnlyAndMissingHomepage(): void {
    $this->loadHomepage()->setPublished()->save();
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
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
    $this->assertSession()->elementTextContains('css', '.ghi-gho-frontpage', 'No homepage container was found for 2028.');
    $this->drupalGet('/admin/content/gho-years/2028/publish');
    $this->assertSession()->elementTextNotContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
    $this->assertSession()->fieldNotExists('change_homepage_status');
    $this->assertSession()->fieldNotExists('make_default');
    $this->submitForm(['revision_log' => 'GHO without a homepage.'], 'Publish');
    $this->container->get('entity_type.manager')->getStorage('gho_year')->resetCache();
    $this->assertTrue(GhoYear::load(2028)->isPublished());
  }

  /**
   * Tests fallback changes and withdrawing the final published container.
   */
  public function testConfirmationOutcomeFallbacks(): void {
    $this->saveDefaultYear(0);
    GhoYear::create(['year' => 2026])->save();
    $this->drupalGet('/admin/content/gho-years/2026/publish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status', 'Latest published homepage container');
    $this->assertSession()->elementTextNotContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing');
    $this->submitForm(['make_default' => 1], 'Publish');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__outcome', 'will no longer switch to the latest published homepage automatically.');
    $this->assertSame(0, $this->loadDefaultYear());

    $this->saveDefaultYear(2027);
    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status', '2027');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing 2026 because the 2027 homepage is unpublished.');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
    // Rebuilding after validation must reflect submitted choices without
    // changing the saved publication state or configured default.
    $this->submitForm(['change_homepage_status' => 1], 'Publish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__result h2', 'After publishing');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__result .ghi-gho-confirm__effect', 'Eligible GHO plans and figures will become public.');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__effect + .ghi-gho-confirm__outcome', 'The frontpage and Operations menu will show 2027.');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing 2026 because the 2027 homepage is unpublished.');
    $this->assertFalse($this->loadHomepage()->isPublished());

    $this->loadYear()->setPublished()->save();
    $this->loadHomepage()->setPublished()->save();
    $this->loadHomepage(2026)->setUnpublished()->save();
    $this->drupalGet('/admin/content/gho-years/2027/unpublish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__result h2', 'After unpublishing');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__result .ghi-gho-confirm__effect', 'GHO-backed plans and figures for this year will no longer be public.');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__effect + .ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2027.');
    $this->submitForm(['change_homepage_status' => 1], 'Unpublish');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'No published homepage container will be available for the frontpage or Operations menu.');
    $this->assertTrue($this->loadHomepage()->isPublished());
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

    $this->saveDefaultYear(2027);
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
  private function loadHomepage(int $year = 2027): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $nodes = $storage->loadByProperties(['type' => 'homepage', 'field_year' => $year]);
    return reset($nodes);
  }

  /**
   * Updates the saved frontpage default on the current layout component.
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
