<?php

namespace Drupal\Tests\ghi_gho\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\ghi_gho\Entity\GhoYear;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests visible dialog actions and reversible, audited publication.
 */
#[Group('ghi_gho')]
class GhoYearModalTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_gho', 'ghi_gin'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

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
    $this->click('.ghi-gho-summary__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $pane = $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane');
    $this->assertTrue($pane->findButton('Publish')->isVisible());
    $this->assertTrue($pane->findButton('Cancel')->isVisible());
    $pane->pressButton('Cancel');
    $this->assertSession()->waitForElementRemoved('css', '.ui-dialog');
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->assertEquals($revision, GhoYear::load(2027)->getRevisionId());

    $this->click('.ghi-gho-summary__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $this->getSession()->getPage()->fillField('Reason for this change', '   ');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertSession()->waitForText('field is required');
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->getSession()->getPage()->fillField('Reason for this change', 'Approved for launch.');
    $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane')->pressButton('Publish');
    $this->assertSession()->waitForElementRemoved('css', '.ui-dialog');
    $this->assertSession()->waitForText('GHO figures are public for eligible plans.');
    $storage->resetCache();
    $this->assertTrue(GhoYear::load(2027)->isPublished());

    $this->click('.ghi-gho-summary__actions a');
    $this->assertSession()->waitForElementVisible('css', '.ui-dialog-buttonpane');
    $pane = $this->getSession()->getPage()->find('css', '.ui-dialog-buttonpane');
    $this->assertTrue($pane->findButton('Unpublish')->isVisible());
    $this->assertTrue($pane->findButton('Cancel')->isVisible());
    $this->getSession()->getPage()->fillField('Reason for this change', 'Return to Draft for testing.');
    $pane->pressButton('Unpublish');
    $this->assertSession()->waitForElementRemoved('css', '.ui-dialog');
    $this->assertSession()->waitForText('GHO figures are not public.');
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->drupalGet('/admin/content/gho-years/2027/revisions');
    $this->assertSession()->pageTextContains('Approved for launch.');
    $this->assertSession()->pageTextContains('Return to Draft for testing.');
  }

}
