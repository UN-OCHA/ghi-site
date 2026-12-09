<?php

namespace Drupal\Tests\ghi_form_elements\FunctionalJavascript;

use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use PHPUnit\Framework\Attributes\Group;
use WebDriver\Key;

/**
 * Tests explicit selection, cancellation and asynchronous suggestion state.
 */
#[Group('ghi_form_elements')]
class TagifyInteractionTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['ghi_form_elements_test'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'gin';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    foreach (['2026', 'Response'] as $name) {
      Term::create(['vid' => 'tags', 'name' => $name])->save();
    }
    $this->drupalLogin($this->drupalCreateUser(['access content', 'access remote content']));
    $this->drupalGet('/ghi-form-elements-test/tagify');
    $this->assertJsCondition('!!document.querySelector("#edit-tags").ghiTagify');
    $this->getSession()->executeScript(<<<'JS'
window.tagifyRequests = [];
const originalFetch = window.fetch;
window.fetch = (...args) => {
  window.tagifyRequests.push(String(args[0]));
  return originalFetch(...args);
};
JS);
  }

  /**
   * Tab, blur and repeated Escape never create or implicitly select a tag.
   */
  public function testDraftCancellation(): void {
    $selector = '#edit-tags + .ghi-tagify .tagify__input';
    $this->assertSession()->elementExists('css', $selector)->click();
    $this->waitForDebounce();
    $this->assertSame(0, $this->getSession()->evaluateScript('window.tagifyRequests.length'));
    $this->assertJsCondition('getComputedStyle(document.querySelector("#edit-tags + .ghi-tagify .tagify__input")).boxShadow === "none"');
    $this->assertJsCondition('getComputedStyle(document.querySelector("#edit-tags + .ghi-tagify")).boxShadow !== "none"');

    $this->sendKeys($selector, '20');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys($selector, Key::ESCAPE);
    $this->sendKeys($selector, Key::ESCAPE);
    $this->assertSession()->fieldExists('Outside')->click();
    $this->assertDraftDiscarded();

    $this->sendKeys($selector, 'jk');
    $this->assertJsCondition('document.body.textContent.includes("No matches. Press Enter to create this tag.")');
    $this->sendKeys($selector, Key::TAB);
    $this->assertJsCondition('document.activeElement.id === "edit-after-tags"');
    $this->assertDraftDiscarded();

    $this->sendKeys($selector, 're');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys($selector, Key::TAB);
    $this->assertDraftDiscarded();

    $this->sendKeys($selector, '20');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->assertSession()->fieldExists('Outside')->click();
    $this->assertDraftDiscarded();

    // Enter still permits intentional new tags on fields with autocreation.
    $this->sendKeys($selector, 'Novel label');
    $this->assertJsCondition('document.body.textContent.includes("No matches. Press Enter to create this tag.")');
    $this->sendKeys($selector, Key::ENTER);
    $this->assertJsCondition('document.querySelector("#edit-tags").ghiTagify.tagify.value.length === 1');
    $value = $this->getSession()->evaluateScript('JSON.parse(document.querySelector("#edit-tags").value)[0]');
    $this->assertSame('Novel label', $value['value']);
    $this->assertArrayNotHasKey('entity_id', $value);
    $stored = $this->getSession()->evaluateScript('document.querySelector("#edit-tags").value');
    $this->sendKeys($selector, '20');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys($selector, Key::ESCAPE);
    $this->assertSession()->fieldExists('Outside')->click();
    $this->assertSame($stored, $this->getSession()->evaluateScript('document.querySelector("#edit-tags").value'));

  }

  /**
   * Suggestions commit full records; clearing/refocusing never revives a list.
   */
  public function testSelectionAndClear(): void {
    // Cover JSON tags, core entity references and custom remote references.
    foreach (['tags' => 're', 'lookup' => 're', 'article' => 'gl'] as $field => $query) {
      $selector = '#edit-' . $field . ' + .ghi-tagify .tagify__input';
      $this->sendKeys($selector, $query);
      $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
      if ($field === 'article') {
        $this->assertSession()->elementExists('css', '.ghi-tagify__suggestion')->click();
      }
      else {
        $this->sendKeys($selector, Key::ENTER);
      }
      $instance = 'document.querySelector("#edit-' . $field . '").ghiTagify.tagify';
      $this->assertJsCondition($instance . '.value.length === 1');
      $title = $this->getSession()->evaluateScript($instance . '.value[0].title');
      $this->assertFalse(ctype_digit($title), 'The selected chip displays a title, never its entity ID.');
      $this->assertNotEmpty($this->getSession()->evaluateScript('document.querySelector("#edit-' . $field . '").value'));
      $this->assertSession()->elementExists('css', '#edit-' . $field . ' + .ghi-tagify .tagify__tag__removeBtn')->click();
      $this->assertJsCondition($instance . '.value.length === 0');
      if ($field !== 'tags') {
        $this->assertJsCondition('document.activeElement === ' . $instance . '.DOM.input');
      }
      $this->waitForDebounce();
      $requests = $this->getSession()->evaluateScript('window.tagifyRequests.length');
      for ($i = 0; $i < 2; $i++) {
        $this->assertSession()->fieldExists('Outside')->click();
        $this->assertSession()->elementExists('css', $selector)->click();
        $this->waitForDebounce();
        $this->assertSession()->elementNotExists('css', '.ghi-tagify-dropdown');
        $this->assertSame($requests, $this->getSession()->evaluateScript('window.tagifyRequests.length'));
      }
    }
  }

  /**
   * Removing a chip cannot temporarily increase the field's height.
   */
  public function testRemovalDoesNotGrowField(): void {
    $selector = '#edit-tags + .ghi-tagify .tagify__input';
    $this->sendKeys($selector, 're');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys($selector, Key::ENTER);
    $this->assertJsCondition('document.querySelector("#edit-tags").ghiTagify.tagify.value.length === 1');
    $this->waitForDebounce();
    $this->getSession()->executeScript(<<<'JS'
const scope = document.querySelector('#edit-tags + .ghi-tagify');
window.tagifyRemovalHeights = [scope.getBoundingClientRect().height];
window.tagifyRemovalMeasured = false;
scope.addEventListener('click', () => {
  const start = performance.now();
  const measure = () => {
    window.tagifyRemovalHeights.push(scope.getBoundingClientRect().height);
    if (performance.now() - start < 700) {
      requestAnimationFrame(measure);
    }
    else {
      window.tagifyRemovalMeasured = true;
    }
  };
  requestAnimationFrame(measure);
}, {capture: true, once: true});
JS);
    $this->assertSession()->elementExists('css', '#edit-tags + .ghi-tagify .tagify__tag__removeBtn')->click();
    $this->assertJsCondition('window.tagifyRemovalMeasured');
    $heights = $this->getSession()->evaluateScript('window.tagifyRemovalHeights');
    $this->assertLessThanOrEqual($heights[0] + 1, max($heights), 'Chip removal does not create a temporary extra row.');
    $this->assertJsCondition('document.querySelector("#edit-tags").ghiTagify.tagify.value.length === 0');
  }

  /**
   * A response arriving after cancellation cannot reopen the suggestion list.
   */
  public function testLateResponse(): void {
    $this->getSession()->executeScript(<<<'JS'
window.fetch = () => new Promise((resolve) => {
  window.releaseTagifyResponse = () => resolve({
    ok: true,
    json: async () => [{entity_id: '145', label: 'Response'}]
  });
});
JS);
    $selector = '#edit-tags + .ghi-tagify .tagify__input';
    $this->sendKeys($selector, 're');
    $this->assertJsCondition('!!window.releaseTagifyResponse');
    $this->sendKeys($selector, Key::ESCAPE);
    $this->getSession()->executeScript('window.releaseTagifyResponse();');
    $this->waitForDebounce();
    $this->assertDraftDiscarded();
  }

  /**
   * Sends real WebDriver keys, including native Tab/blur behavior.
   */
  private function sendKeys(string $selector, string $keys): void {
    $driver = $this->getSession()->getDriver();
    $element = $driver->getWebDriverSession()->element('css selector', $selector);
    $element->postValue($driver->isW3C() ? ['text' => $keys] : ['value' => [$keys]]);
  }

  /**
   * Waits past the search debounce before checking that no request was issued.
   */
  private function waitForDebounce(): void {
    $this->getSession()->executeScript('window.tagifyDebounceSettled = false; setTimeout(() => { window.tagifyDebounceSettled = true; }, 400);');
    $this->assertJsCondition('window.tagifyDebounceSettled');
  }

  /**
   * Asserts cancellation leaves existing form values and no pending query.
   */
  private function assertDraftDiscarded(): void {
    $this->assertJsCondition('document.querySelector("#edit-tags").ghiTagify.tagify.value.length === 0');
    $this->assertJsCondition('document.querySelector("#edit-tags").ghiTagify.tagify.state.inputText === ""');
    $this->assertSession()->elementNotExists('css', '.ghi-tagify-dropdown');
    $this->assertContains($this->getSession()->evaluateScript('document.querySelector("#edit-tags").value'), ['', '[]']);
  }

}
