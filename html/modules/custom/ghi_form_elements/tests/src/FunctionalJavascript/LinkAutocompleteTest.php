<?php

namespace Drupal\Tests\ghi_form_elements\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\system\Entity\Menu;
use PHPUnit\Framework\Attributes\Group;
use WebDriver\Key;

/**
 * Tests keyboard suggestion selection without losing freeform link support.
 */
#[Group('ghi_form_elements')]
class LinkAutocompleteTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_form_elements', 'menu_item_extras', 'ghi_menu', 'menu_ui'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'gin';

  /**
   * Country and year searches match separated title words and require both.
   */
  public function testMenuLinkWordMatching(): void {
    NodeType::create(['type' => 'autocomplete_page', 'name' => 'Autocomplete page'])->save();
    NodeType::create(['type' => 'homepage', 'name' => 'Homepage container'])->save();
    $destination = Node::create([
      'type' => 'autocomplete_page',
      'title' => 'Afghanistan Humanitarian Needs and Response Plan 2026',
      'status' => 1,
    ]);
    $destination->save();
    $other_titles = [
      'Afghanistan Humanitarian Needs and Response Plan 2025',
      'Pakistan Humanitarian Needs and Response Plan 2026',
    ];
    foreach ($other_titles as $title) {
      Node::create(['type' => 'autocomplete_page', 'title' => $title, 'status' => 1])->save();
    }
    // Exclusions must run before the match limit: internal containers must
    // neither appear nor crowd a legitimate standalone page out of results.
    for ($i = 0; $i < 105; $i++) {
      Node::create([
        'type' => 'homepage',
        'title' => 'Afghanistan 2026 homepage container ' . $i,
        'status' => 1,
      ])->save();
    }
    Menu::create(['id' => 'selector_test', 'label' => 'Selector test'])->save();
    $link = MenuLinkContent::create([
      'title' => 'Plan menu link',
      'menu_name' => 'selector_test',
      'link' => ['uri' => 'internal:/initial-path'],
    ]);
    $link->save();
    $this->drupalLogin($this->drupalCreateUser(['administer menu', 'access content']));
    $this->drupalGet($link->toUrl('edit-form'));
    $settings = $this->getSession()->evaluateScript('JSON.parse(document.querySelector("#edit-link-0-uri").getAttribute("data-ghi-tagify") || "null")');
    $this->assertNull($settings, 'Menu links retain the native URL-compatible autocomplete.');
    foreach (['Afghanistan 2026', ' 2026   Afghanistan '] as $search) {
      $this->assertSession()->fieldExists('link[0][uri]')->setValue($search);
      $this->assertSession()->waitForElementVisible('css', '.ui-autocomplete .ui-state-active');
      $this->assertSession()->elementsCount('css', '.ui-autocomplete .ui-menu-item', 1);
      $this->assertSession()->elementTextContains('css', '.ui-autocomplete .ui-state-active', $destination->getTitle());
      $this->sendKeys('#edit-link-0-uri', Key::ESCAPE);
    }
    $this->assertSession()->fieldExists('link[0][uri]')->setValue('Afghanistan 2026');
    $this->assertSession()->waitForElementVisible('css', '.ui-autocomplete .ui-state-active');
    $this->sendKeys('#edit-link-0-uri', Key::ENTER);
    $this->assertSession()->buttonExists('Save')->press();
    $this->drupalGet($link->toUrl('edit-form'));
    $this->assertSession()->fieldValueEquals('link[0][uri]', $destination->getTitle() . ' (' . $destination->id() . ')');
  }

  /**
   * Enter commits the first match; Tab and Escape preserve a freeform draft.
   */
  public function testMenuLinkKeyboardSelection(): void {
    NodeType::create(['type' => 'autocomplete_page', 'name' => 'Autocomplete page'])->save();
    $destinations = [];
    foreach (['A', 'B'] as $suffix) {
      $destination = Node::create([
        'type' => 'autocomplete_page',
        'title' => 'Autocomplete destination ' . $suffix,
        'status' => 1,
      ]);
      $destination->save();
      $destinations[] = $destination;
    }
    $expected_reference = 'Autocomplete destination A (' . $destinations[0]->id() . ')';
    Menu::create(['id' => 'selector_test', 'label' => 'Selector test'])->save();
    $link = MenuLinkContent::create([
      'title' => 'Autocomplete menu link',
      'menu_name' => 'selector_test',
      'link' => ['uri' => 'internal:/initial-path'],
    ]);
    $link->save();
    $this->drupalLogin($this->drupalCreateUser(['administer menu', 'access content']));
    $this->drupalGet($link->toUrl('edit-form'));
    $selector = '#edit-link-0-uri';
    $field = $this->assertSession()->fieldExists('link[0][uri]');
    $field->setValue('Autocomplete destination');
    $this->assertSession()->waitForElementVisible('css', '.ui-autocomplete .ui-state-active');
    $this->assertSession()->elementTextContains('css', '.ui-autocomplete .ui-state-active', 'Autocomplete destination A');
    $this->assertSame('Autocomplete destination', $field->getValue());
    $this->sendKeys($selector, Key::TAB);
    $this->assertSame('Autocomplete destination', $field->getValue());
    $this->assertJsCondition('document.activeElement.id !== "edit-link-0-uri"');

    $field->setValue('Autocomplete destination A');
    $this->assertSession()->waitForElementVisible('css', '.ui-autocomplete .ui-state-active');
    $this->sendKeys($selector, Key::ESCAPE);
    $this->assertSame('Autocomplete destination A', $field->getValue());

    $field->setValue('Autocomplete destination');
    $this->assertSession()->waitForElementVisible('css', '.ui-autocomplete .ui-state-active');
    $this->sendKeys($selector, Key::ENTER);
    $this->assertSame($expected_reference, $field->getValue());
    $this->assertSession()->buttonExists('Save')->press();
    $this->drupalGet($link->toUrl('edit-form'));
    $this->assertSession()->fieldValueEquals('link[0][uri]', $expected_reference);

    foreach (['https://example.com/target', '/example-path', '#example-anchor'] as $value) {
      $this->assertSession()->fieldExists('link[0][uri]')->setValue($value);
      $this->sendKeys($selector, Key::TAB);
      $this->assertSession()->fieldValueEquals('link[0][uri]', $value);
      $this->assertSession()->buttonExists('Save')->press();
      $this->drupalGet($link->toUrl('edit-form'));
      $this->assertSession()->fieldValueEquals('link[0][uri]', $value);
    }
  }

  /**
   * Sends native keys so the autocomplete handles real Enter, Escape and Tab.
   */
  private function sendKeys(string $selector, string $keys): void {
    $driver = $this->getSession()->getDriver();
    $element = $driver->getWebDriverSession()->element('css selector', $selector);
    $element->postValue($driver->isW3C() ? ['text' => $keys] : ['value' => [$keys]]);
  }

}
