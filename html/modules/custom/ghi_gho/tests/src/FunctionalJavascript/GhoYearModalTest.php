<?php

namespace Drupal\Tests\ghi_gho\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\page_manager\Entity\Page;
use Drupal\page_manager\Entity\PageVariant;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests visible dialog actions and reversible, audited publication.
 */
#[Group('ghi_gho')]
class GhoYearModalTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'ghi_gho', 'ghi_gin', 'inline_form_errors', 'node', 'field',
    'page_manager', 'layout_builder',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'gin';

  /**
   * {@inheritdoc}
   */
  protected static $configSchemaCheckerExclusions = [
    // Existing HPC block settings have no configuration schema.
    'page_manager.page_variant.homepage_test',
  ];

  /**
   * Tests Cancel, validation, publication and unpublication in actual dialogs.
   */
  public function testPublicationDialogs(): void {
    $year = GhoYear::create(['year' => 2027]);
    $year->save();
    $revision = $year->getRevisionId();
    $storage = $this->container->get('entity_type.manager')->getStorage('gho_year');
    $this->drupalLogin($this->drupalCreateUser(['manage gho publication']));
    $this->drupalGet('/admin/content/gho-years/2027');
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $pane = $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane');
    $this->assertTrue($pane->findButton('Publish')->isVisible());
    $this->assertTrue($pane->findButton('Cancel')->isVisible());
    $pane->pressButton('Cancel');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->assertEquals($revision, GhoYear::load(2027)->getRevisionId());

    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->getSession()->getPage()->fillField('Reason for this change', '   ');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForText('field is required'));
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->getSession()->getPage()->fillField('Reason for this change', 'Approved for launch.');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertTrue($this->assertSession()->waitForText('GHO figures are public for eligible plans.'));
    $storage->resetCache();
    $this->assertTrue(GhoYear::load(2027)->isPublished());

    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $pane = $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane');
    $this->assertTrue($pane->findButton('Unpublish')->isVisible());
    $this->assertTrue($pane->findButton('Cancel')->isVisible());
    $this->getSession()->getPage()->fillField('Reason for this change', 'Return to Draft for testing.');
    $pane->pressButton('Unpublish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertTrue($this->assertSession()->waitForText('GHO figures are not public.'));
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->drupalGet('/admin/content/gho-years/2027/revisions');
    $this->assertSession()->pageTextContains('Approved for launch.');
    $this->assertSession()->pageTextContains('Return to Draft for testing.');

    $this->drupalGet('/admin/content/gho-years');
    $this->click('.dropbutton-toggle button');
    $this->clickLink('Publish');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->getSession()->getPage()->fillField('Reason for this change', 'Publish from the listing.');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertSession()->waitForElementVisible('css', '.ghi-gho-status--published');
    $this->assertSession()->addressEquals('/admin/content/gho-years');
    $this->click('.dropbutton-toggle button');
    $this->clickLink('Unpublish');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->getSession()->getPage()->fillField('Reason for this change', 'Unpublish from the listing.');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Unpublish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertSession()->waitForElementVisible('css', '.ghi-gho-status--draft');
    $this->assertSession()->addressEquals('/admin/content/gho-years');
  }

  /**
   * Tests optional controls, dependent choices and an AJAX validation rebuild.
   */
  public function testHomepageOptions(): void {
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
    $this->drupalLogin($this->drupalCreateUser([
      'manage gho publication', 'administer pages', 'administer nodes',
      'bypass node access',
    ]));
    $this->drupalGet('/admin/content/gho-years/2027', ['query' => ['view' => 'frontpage']]);
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $page = $this->getSession()->getPage();
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__options', 'Optional.');
    $this->assertSession()->checkboxNotChecked('change_homepage_status');
    $this->assertSession()->checkboxNotChecked('make_default');
    $this->assertTrue($page->findField('make_default')->hasAttribute('disabled'));
    $page->checkField('change_homepage_status');
    $this->assertSession()->waitForElement('css', 'input[name="make_default"]:not([disabled])');
    $page->checkField('make_default');
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForText('field is required'));
    $this->assertSession()->checkboxChecked('change_homepage_status');
    $this->assertSession()->checkboxChecked('make_default');
    $this->assertFalse($page->findField('make_default')->hasAttribute('disabled'));
    $page->fillField('Reason for this change', 'Coordinated launch from the dialog.');
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertTrue($this->assertSession()->waitForText('GHO figures are public for eligible plans.'));
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->assertSession()->pageTextContains('The frontpage is configured to default to 2027.');
    $this->assertSession()->checkboxNotChecked('change_homepage_status');
    $page->checkField('change_homepage_status');
    $page->selectFieldOption('replacement_year', '2026');
    $page->fillField('Reason for this change', 'Withdraw the combined launch.');
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Unpublish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->drupalGet('/admin/content/gho-years/2027', ['query' => ['view' => 'frontpage']]);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Draft');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__configured', '2026');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__displayed', '2026');
    $page->pressButton('Publish homepage container');
    $this->assertSession()->assertWaitOnAjaxRequest();
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Published');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__configured', '2026');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-heading .ghi-gho-status', 'Draft');
    $this->assertSame(['Unpublish homepage container'], array_map(fn ($button) => $button->getValue(), $page->findAll('css', '#ghi-gho-homepage-publication-form input[type="submit"]')));
    $page->pressButton('Unpublish homepage container');
    $this->assertSession()->assertWaitOnAjaxRequest();
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Draft');
  }

}
