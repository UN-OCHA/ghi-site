<?php

namespace Drupal\Tests\ghi_plans\Functional;

use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\ghi_base_objects\Traits\BaseObjectTestTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests leaving plan settings with the GHO preview context preserved.
 */
#[Group('ghi_plans')]
class GhoPreviewPlanEditTest extends BrowserTestBase {

  use BaseObjectTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_plans'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests Save destinations and a scoped Back action without editing data.
   */
  public function testPreviewReturn(): void {
    $this->createBaseObjectType(['id' => 'plan', 'label' => 'Plan', 'field_year' => 'Year']);
    $this->createField('base_object', 'plan', 'boolean', 'field_visible_on_global_pages', 'Global visibility');
    $this->createField('base_object', 'plan', 'boolean', 'field_is_part_of_gho', 'GHO inclusion');
    $plan = $this->createBaseObject([
      'type' => 'plan',
      'name' => 'Example plan',
      'field_year' => 2027,
      'field_original_id' => 10,
    ]);
    $this->container->get('entity_display.repository')->getFormDisplay('base_object', 'plan')
      ->setComponent('field_visible_on_global_pages', ['type' => 'boolean_checkbox'])->save();
    GhoYear::create(['year' => 2027])->save();
    $this->drupalLogin($this->drupalCreateUser(['administer base object entities', 'manage gho publication']));

    foreach (['plans', 'figures'] as $preview) {
      $destination = '/admin/content/gho-years/2027?view=publication&preview=' . $preview . '#gho-plan-10';
      $this->drupalGet($plan->toUrl('edit-form', ['query' => ['destination' => $destination]]));
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->buttonExists('Back to GHO preview');
      $this->submitForm([], 'Save');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSame('/admin/content/gho-years/2027', parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH));
      $this->assertSame('view=publication&preview=' . $preview, parse_url($this->getSession()->getCurrentUrl(), PHP_URL_QUERY));

      $this->drupalGet($plan->toUrl('edit-form', ['query' => ['destination' => $destination]]));
      $this->submitForm(['field_visible_on_global_pages[value]' => 1], 'Back to GHO preview');
      $this->assertSame('/admin/content/gho-years/2027', parse_url($this->getSession()->getCurrentUrl(), PHP_URL_PATH));
      $this->assertSame('view=publication&preview=' . $preview, parse_url($this->getSession()->getCurrentUrl(), PHP_URL_QUERY));
      $saved = $this->container->get('entity_type.manager')->getStorage('base_object')->loadUnchanged($plan->id());
      $this->assertFalse((bool) $saved->get('field_visible_on_global_pages')->value);
    }

    $this->drupalGet($plan->toUrl('edit-form'));
    $this->assertSession()->buttonNotExists('Back to GHO preview');
    $this->drupalGet($plan->toUrl('edit-form', ['query' => ['destination' => '/admin/content']]));
    $this->assertSession()->buttonNotExists('Back to GHO preview');
  }

}
