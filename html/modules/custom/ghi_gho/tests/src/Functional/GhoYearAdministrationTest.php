<?php

namespace Drupal\Tests\ghi_gho\Functional;

use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Exercises year creation, access, publication forms and revision history.
 */
#[Group('ghi_gho')]
class GhoYearAdministrationTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_gho', 'stringoverrides'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests publication is explicit, audited and inaccessible to other users.
   */
  public function testAdministration(): void {
    $this->config('stringoverrides.string_override.en')->set('contexts', [[
      'context' => '',
      'translations' => [
        ['source' => 'Publish', 'translation' => 'Display'],
        ['source' => 'Published', 'translation' => 'Displayed'],
      ],
    ],
    ])->save();
    $this->container->get('cache.default')->delete('stringoverrides:translation_for_en');
    $this->drupalGet('/admin/content/gho-years');
    $this->assertSession()->statusCodeEquals(403);
    $account = $this->drupalCreateUser(['manage gho publication']);
    $this->drupalLogin($account);
    $this->drupalGet('/admin/content/gho-years/add');
    $this->assertSession()->fieldValueEquals('year_input', (string) date('Y'));
    $this->submitForm(['year_input' => ''], 'Save');
    $this->assertSession()->pageTextContains('Year field is required.');
    $this->submitForm(['year_input' => '2027'], 'Save');
    $this->assertSession()->pageTextContains('Created GHO 2027 as Draft.');
    $this->assertSession()->elementTextContains('css', 'h1', 'GHO 2027');
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->drupalGet('/admin/content/gho-years');
    $this->assertSession()->linkExists('Publish');

    $this->drupalGet('/admin/content/gho-years/add');
    $this->assertSession()->fieldValueEquals('year_input', '2028');
    $this->submitForm(['year_input' => '2027'], 'Save');
    $this->assertSession()->pageTextContains('This GHO year already exists.');

    $this->drupalGet('/admin/content/gho-years/2027/publish');
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->submitForm(['revision_log' => '   '], 'Publish');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->submitForm(['revision_log' => 'Approved for GHO launch.'], 'Publish');
    $storage = $this->container->get('entity_type.manager')->getStorage('gho_year');
    $storage->resetCache();
    $this->assertTrue(GhoYear::load(2027)->isPublished());
    $this->assertSession()->elementTextEquals('css', '.ghi-gho-heading .ghi-gho-status', 'Published');

    $this->drupalGet('/admin/content/gho-years/2027/unpublish');
    $this->submitForm(['revision_log' => 'Publication withdrawn.'], 'Unpublish');
    $storage->resetCache();
    $this->assertFalse(GhoYear::load(2027)->isPublished());
    $this->drupalGet('/admin/content/gho-years/2027/revisions');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Approved for GHO launch.');
    $this->assertSession()->pageTextContains('Publication withdrawn.');

    $this->drupalLogout();
    foreach (['', '/publish', '/unpublish', '/revisions'] as $suffix) {
      $this->drupalGet('/admin/content/gho-years/2027' . $suffix);
      $this->assertSession()->statusCodeEquals(403);
    }
  }

}
