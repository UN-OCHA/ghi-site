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
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__result .ghi-gho-confirm__effect', 'Eligible GHO plans and figures will become public.');
    $this->assertSession()->elementNotExists('css', '.ghi-gho-confirm__outcome');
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
    $this->assertSession()->elementNotExists('css', '.ui-dialog .messages--error');
    $this->assertTrue($this->getSession()->getPage()->find('css', '.ui-dialog .form-item__error-message')->isVisible());
    $this->assertSame('true', $this->getSession()->getPage()->findField('revision_log')->getAttribute('aria-invalid'));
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
   * Tests general errors remain banners alongside inline field validation.
   */
  public function testGeneralErrorsRemainVisible(): void {
    GhoYear::create(['year' => 2027])->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('gho_year');
    $this->drupalLogin($this->drupalCreateUser(['manage gho publication']));
    $this->drupalGet('/admin/content/gho-years/2027');
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $changed = $storage->loadUnchanged(2027);
    $changed->setRevisionLogMessage('Changed by another editor while the dialog was open.');
    $changed->save();

    $page = $this->getSession()->getPage();
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForText('The publication decision has changed.'));
    $banner = $this->assertSession()->waitForElementVisible('css', '.ui-dialog .messages--error');
    $this->assertStringContainsString('The publication decision has changed.', $banner->getText());
    $this->assertStringNotContainsString('Reason for this change', $banner->getText());
    $this->assertTrue($page->find('css', '.ui-dialog .form-item__error-message')->isVisible());

    $page->fillField('Reason for this change', 'Try to publish the stale decision.');
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertSession()->assertWaitOnAjaxRequest();
    $this->assertSession()->elementTextContains('css', '.ui-dialog .messages--error', 'The publication decision has changed.');
    $this->assertSession()->elementNotExists('css', '.ui-dialog .form-item__error-message');
    $this->assertFalse($storage->loadUnchanged(2027)->isPublished());
  }

  /**
   * Tests optional controls, dependent choices and an AJAX validation rebuild.
   */
  public function testHomepageOptions(): void {
    NodeType::create(['type' => 'homepage', 'name' => 'Homepage'])->save();
    FieldStorageConfig::create(['entity_type' => 'node', 'field_name' => 'field_year', 'type' => 'integer'])->save();
    FieldConfig::create(['entity_type' => 'node', 'bundle' => 'homepage', 'field_name' => 'field_year'])->save();
    foreach ([2025 => TRUE, 2026 => TRUE, 2027 => FALSE] as $year => $published) {
      Node::create(['type' => 'homepage', 'title' => (string) $year, 'field_year' => $year, 'status' => $published])->save();
    }
    GhoYear::create(['year' => 2026])->save();
    GhoYear::create(['year' => 2027])->save();
    GhoYear::create(['year' => 2028])->save();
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
            'hpc' => ['year' => 2027],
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
    $this->drupalGet('/admin/content/gho-years/2028');
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--homepage', 'Homepage container 2028 Not available');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status--danger', '2027');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing 2026 because the 2027 homepage is unpublished.');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'No homepage container is available for 2028.');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--homepage .gin-status', 'Not available');
    $this->assertSession()->elementsCount('css', '.ghi-gho-confirm__group', 2);
    $this->assertSession()->elementNotExists('css', '.ghi-gho-confirm__options > p');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Cancel');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));

    // Saving the fallback as the default changes future behaviour even
    // though visitors keep seeing the same year.
    $this->drupalGet('/admin/content/gho-years/2026', ['query' => ['view' => 'frontpage']]);
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $page = $this->getSession()->getPage();
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status', '2027');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing 2026 because the 2027 homepage is unpublished.');
    $page->checkField('make_default');
    $this->assertTrue($this->assertSession()->waitForText('2026 will become the default.'));
    $this->assertSession()->elementsCount('css', '.ghi-gho-confirm__effect', 1);
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__result .ghi-gho-confirm__effect', 'Eligible GHO plans and figures will become public.');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__outcome', 'won’t switch when the 2027 homepage is published.');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status', '2027');
    $page->uncheckField('make_default');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will stay on 2026.'));
    $page->checkField('make_default');
    $page->fillField('Reason for this change', 'Keep the current year as the default.');
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertTrue($this->assertSession()->waitForText('GHO figures are public for eligible plans.'));

    $this->drupalGet('/admin/content/gho-years/2027', ['query' => ['view' => 'frontpage']]);
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->assertSession()->elementsCount('css', '.ghi-gho-confirm__group', 2);
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--homepage', 'Homepage container 2027 Draft');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Frontpage default year 2026');
    $this->assertSession()->elementTextNotContains('css', '.ghi-gho-confirm__group--frontpage', 'Currently showing');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status--warning', '2026');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--homepage .gin-status--warning', 'Draft');
    $this->assertSession()->elementNotExists('css', '.ghi-gho-confirm__options > p');
    $this->assertSession()->checkboxNotChecked('change_homepage_status');
    $this->assertSession()->checkboxNotChecked('make_default');
    $this->assertTrue($page->findField('make_default')->hasAttribute('disabled'));
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
    $page->checkField('change_homepage_status');
    $this->assertSession()->waitForElement('css', 'input[name="make_default"]:not([disabled])');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
    $page->checkField('make_default');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will show 2027.'));
    $page->uncheckField('change_homepage_status');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will stay on 2026.'));
    $page->checkField('change_homepage_status');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will show 2027.'));
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForText('field is required'));
    $this->assertSession()->elementNotExists('css', '.ui-dialog .messages--error');
    $this->assertSession()->checkboxChecked('change_homepage_status');
    $this->assertSession()->checkboxChecked('make_default');
    $this->assertFalse($page->findField('make_default')->hasAttribute('disabled'));
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will show 2027.');
    $page->fillField('Reason for this change', 'Coordinated launch from the dialog.');
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $this->assertTrue($this->assertSession()->waitForText('GHO figures are public for eligible plans.'));
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->assertSession()->elementTextContains('css', '.ghi-gho-confirm__group--frontpage', 'Frontpage default year 2027');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--frontpage .gin-status--success', '2027');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__group--homepage .gin-status--success', 'Published');
    $this->assertSession()->checkboxNotChecked('change_homepage_status');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2027.');
    $page->checkField('change_homepage_status');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will show 2026.'));
    $page->selectFieldOption('replacement_year', '2025');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will show 2025.'));
    $page->selectFieldOption('replacement_year', '2026');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will show 2026.'));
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
    $this->click('.ghi-gho-heading__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->assertSession()->fieldNotExists('change_homepage_status');
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-confirm__outcome', 'The frontpage and Operations menu will stay on 2026.');
    $page->checkField('make_default');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will show 2027.'));
    $page->uncheckField('make_default');
    $this->assertTrue($this->assertSession()->waitForText('The frontpage and Operations menu will stay on 2026.'));
    $page->find('css', '.ui-dialog-buttonpane')->pressButton('Cancel');
    $this->assertTrue($this->assertSession()->waitForElementRemoved('css', '.ui-dialog'));
    $page->pressButton('Unpublish homepage container');
    $this->assertSession()->assertWaitOnAjaxRequest();
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-frontpage__status', 'Draft');
  }

}
