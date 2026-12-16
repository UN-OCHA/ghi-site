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
  protected static $modules = ['ghi_form_elements_test', 'gin_lb'];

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
   * A cleared article can be restored immediately or during a pending search.
   */
  public function testCancelReplacement(): void {
    $selector = '#edit-existing-article + .ghi-tagify';
    $input = 'document.querySelector("#edit-existing-article")';
    $reference = $this->getSession()->evaluateScript($input . '.value');
    $metadata = $this->assertSession()->elementExists('css', $selector . ' .ghi-tagify__tag')->getText();
    $select_button = $this->assertSession()->buttonExists('Select this article');
    $this->assertTrue($select_button->isVisible());
    for ($i = 0; $i < 2; $i++) {
      $this->assertSession()->elementExists('css', $selector . ' .tagify__tag__removeBtn')->click();
      $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__cancel-change');
      $this->assertJsCondition('jQuery("#edit-select-existing-article").is(":hidden")');
      $this->assertFalse($select_button->isVisible());
      $this->assertJsCondition(<<<'JS'
(() => {
  const field = document.querySelector('#edit-existing-article + .ghi-tagify').getBoundingClientRect();
  const help = document.getElementById('edit-existing-article--description').getBoundingClientRect();
  const cancel = document.querySelector('.ghi-tagify__cancel-change').getBoundingClientRect();
  return help.top >= field.bottom && help.bottom <= cancel.top;
})()
JS);
      if ($i) {
        $this->getSession()->executeScript(<<<'JS'
window.fetch = () => new Promise((resolve) => {
  window.releaseReplacementResponse = () => resolve({ok: true, json: async () => []});
});
JS);
        $this->sendKeys($selector . ' .tagify__input', 'new search');
        $this->assertJsCondition('!!window.releaseReplacementResponse');
      }
      $this->assertSession()->buttonExists('Cancel change')->click();
      $this->assertJsCondition($input . '.ghiTagify.tagify.value.length === 1');
      $this->assertSame($reference, $this->getSession()->evaluateScript($input . '.value'));
      $this->assertJsCondition('jQuery("#edit-select-existing-article").is(":visible")');
      $this->assertTrue($select_button->isVisible());
      $this->assertSame($metadata, $this->assertSession()->elementExists('css', $selector . ' .ghi-tagify__tag')->getText());
      $this->assertFalse($this->assertSession()->buttonExists('Cancel change')->isVisible());
      $this->assertSession()->elementNotExists('css', '.ghi-tagify-dropdown');
    }
    $this->getSession()->executeScript('window.releaseReplacementResponse();');
    $this->waitForDebounce();
    $this->assertSession()->elementNotExists('css', '.ghi-tagify-dropdown');
    $this->assertSame($reference, $this->getSession()->evaluateScript($input . '.value'));
  }

  /**
   * Replacement candidates stay separate through cancellation and AJAX.
   */
  public function testExplicitReplacement(): void {
    foreach (['replacement_article' => 'Global', 'wizard_article' => 'Global', 'replacement_document' => 'Long'] as $name => $query) {
      $id = 'edit-' . str_replace('_', '-', $name);
      $item = '.js-form-item-' . str_replace('_', '-', $name);
      $scope = $item . ' .ghi-tagify';
      $selector = $scope . ' .tagify__input';
      $actions = '[data-ghi-tagify-replacement="' . $name . '"]';
      $original = 'document.querySelector("[data-drupal-selector=' . $id . ']")';
      $reference = $this->getSession()->evaluateScript($original . '.value');
      $current = $this->assertSession()->elementExists('css', $item . ' .ghi-tagify__current')->getText();
      $this->assertFalse($this->assertSession()->elementExists('css', $scope)->isVisible());
      if ($name === 'replacement_article') {
        $this->assertFalse($this->assertSession()->elementExists('css', '[data-ghi-tagify-confirm="replacement_article"]')->isVisible());
      }
      $this->assertSession()->elementExists('css', $actions . ' button')->click();
      $this->assertSession()->waitForElementVisible('css', $selector);
      $this->assertSame($reference, $this->getSession()->evaluateScript($original . '.value'));
      // Cancel is available even before a query or candidate exists.
      $this->assertSession()->elementExists('css', $actions . ' button:last-child')->click();
      $this->assertFalse($this->assertSession()->elementExists('css', $scope)->isVisible());
      $this->assertSame($reference, $this->getSession()->evaluateScript($original . '.value'));
      $this->assertSession()->elementExists('css', $actions . ' button')->click();
      $this->sendKeys($selector, $query);
      $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
      $this->assertSession()->elementExists('css', '.ghi-tagify__suggestion')->click();
      $this->assertJsCondition($original . '.ghiTagify.tagify.value.length === 1');
      if ($name === 'replacement_article') {
        $this->assertTrue($this->assertSession()->elementExists('css', '[data-ghi-tagify-confirm="replacement_article"]')->isVisible());
      }
      $this->assertSame($reference, $this->getSession()->evaluateScript($original . '.value'));
      $this->assertStringContainsString($current, $this->assertSession()->elementExists('css', $item . ' .ghi-tagify__current')->getText());
      $this->assertSession()->elementExists('css', $actions . ' button:last-child')->click();
      $this->assertSame($reference, $this->getSession()->evaluateScript($original . '.value'));
      $this->assertFalse($this->assertSession()->elementExists('css', $scope)->isVisible());
      $this->assertSession()->elementExists('css', $actions . ' button')->click();
      $this->sendKeys($selector, $query);
      $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
      $this->sendKeys($selector, Key::ENTER);
      $this->assertJsCondition($original . '.ghiTagify.tagify.value.length === 1');
      // Other form actions submit the active reference, not the candidate.
      $this->assertSession()->buttonExists('Rebuild')->click();
      $this->assertSession()->assertWaitOnAjaxRequest();
      $this->assertSame($reference, $this->getSession()->evaluateScript($original . '.value'));
      $this->assertFalse($this->assertSession()->elementExists('css', $scope)->isVisible());
      $this->assertSession()->elementExists('css', $actions . ' button')->click();
      $this->sendKeys($selector, $query);
      $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
      $this->sendKeys($selector, Key::ENTER);
      if ($name === 'replacement_document') {
        $this->assertSession()->elementExists('css', $actions . ' button:nth-child(2)')->click();
      }
      else {
        // Keyboard activation must commit before Drupal serializes the form.
        $this->sendKeys('[data-ghi-tagify-confirm="' . $name . '"]', Key::ENTER);
        $this->assertSession()->assertWaitOnAjaxRequest();
      }
      $this->assertNotSame($reference, $this->getSession()->evaluateScript($original . '.value'));
      $this->assertFalse($this->assertSession()->elementExists('css', $scope)->isVisible());
      $selected = $this->getSession()->evaluateScript($original . '.value');
      $this->assertSession()->buttonExists('Rebuild')->click();
      $this->assertSession()->assertWaitOnAjaxRequest();
      $this->assertSame($selected, $this->getSession()->evaluateScript($original . '.value'));
    }
    $this->assertSession()->elementNotExists('css', '.js-form-item-locked-article .ghi-tagify__replacement-actions');
  }

  /**
   * New references start searchable and only submit after confirmation.
   */
  public function testInitialReplacementSelection(): void {
    $selector = '#edit-empty-replacement-replacement .tagify__input';
    $this->assertTrue($this->assertSession()->elementExists('css', $selector)->isVisible());
    $this->assertSession()->elementNotExists('css', '.js-form-item-empty-replacement button:not([hidden]):last-child');
    $this->sendKeys($selector, 'Global');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys($selector, Key::ENTER);
    $this->assertJsCondition('document.getElementById("edit-empty-replacement").ghiTagify.tagify.value.length === 1');
    $title = $this->getSession()->evaluateScript('document.getElementById("edit-empty-replacement").ghiTagify.tagify.value[0].title');
    $this->assertEmpty($this->getSession()->evaluateScript('document.getElementById("edit-empty-replacement").value'));
    $this->assertSession()->elementExists('css', '.js-form-item-empty-replacement .ghi-tagify__replacement-actions button:nth-child(2)')->click();
    $this->assertNotEmpty($this->getSession()->evaluateScript('document.getElementById("edit-empty-replacement").value'));
    $this->assertFalse($this->assertSession()->elementExists('css', '#edit-empty-replacement-replacement')->isVisible());
    $current = $this->getSession()->evaluateScript('document.getElementById("edit-empty-replacement").value');
    $this->assertSession()->buttonExists('Rebuild')->click();
    $this->assertSession()->assertWaitOnAjaxRequest();
    $original = 'document.querySelector("[data-drupal-selector=edit-empty-replacement]")';
    $this->assertSame($current, $this->getSession()->evaluateScript($original . '.value'));
    $this->assertSession()->elementExists('css', '[data-ghi-tagify-replacement="empty_replacement"] button')->click();
    $selector = '.js-form-item-empty-replacement .tagify__input';
    // The mouse pointer can highlight another result during the first search.
    // Use the selected title so Enter reselects that same article after AJAX.
    $this->sendKeys($selector, $title);
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys($selector, Key::ENTER);
    $this->assertJsCondition('document.querySelector(".js-form-item-empty-replacement .ghi-tagify").hidden');
    $this->assertSame($current, $this->getSession()->evaluateScript($original . '.value'));
  }

  /**
   * Search instructions reflect selected values, including locked defaults.
   */
  public function testSearchDescriptions(): void {
    foreach (['article' => 'gl', 'document' => 'Long'] as $field => $query) {
      $description = $this->assertSession()->elementExists('css', '#edit-' . $field . '--description');
      $selector = '#edit-' . $field . ' + .ghi-tagify .tagify__input';
      $input = $this->assertSession()->elementExists('css', $selector);
      $this->assertTrue($description->isVisible());
      $this->assertStringContainsString('edit-' . $field . '--description', $input->getAttribute('aria-describedby'));
      $this->sendKeys($selector, $query);
      $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
      $this->sendKeys($selector, Key::ENTER);
      $this->assertJsCondition('document.getElementById("edit-' . $field . '--description").hidden');
      $this->assertFalse($description->isVisible());
      $this->assertEmpty($input->getAttribute('aria-describedby'));
      $this->assertSession()->elementExists('css', '#edit-' . $field . ' + .ghi-tagify .tagify__tag__removeBtn')->click();
      $this->assertJsCondition('!document.getElementById("edit-' . $field . '--description").hidden');
      $this->assertTrue($description->isVisible());
      $this->assertStringContainsString('edit-' . $field . '--description', $input->getAttribute('aria-describedby'));
    }
    $this->assertFalse($this->assertSession()->elementExists('css', '#edit-locked-article--description')->isVisible());
    $this->assertSession()->elementExists('css', '#edit-locked-article + .ghi-tagify .ghi-tagify__tag');

    // General reference help remains useful after a selection.
    $this->sendKeys('#edit-lookup + .ghi-tagify .tagify__input', 're');
    $this->assertSession()->waitForElementVisible('css', '.ghi-tagify__suggestion');
    $this->sendKeys('#edit-lookup + .ghi-tagify .tagify__input', Key::ENTER);
    $this->assertTrue($this->assertSession()->elementExists('css', '#edit-lookup--description')->isVisible());
  }

  /**
   * Reattaching behaviors preserves label focus and explicit persistent help.
   */
  public function testReattachPreservesLabelsAndDescriptions(): void {
    $this->getSession()->executeScript(<<<'JS'
const original = document.querySelector('#edit-replacement-article');
const config = JSON.parse(original.dataset.ghiTagify);
config.hideDescriptionWhenSelected = false;
original.dataset.ghiTagify = JSON.stringify(config);
Drupal.behaviors.ghiTagify.detach(document, {}, 'unload');
Drupal.behaviors.ghiTagify.attach(document);
JS);
    $this->assertSession()->elementExists('css', 'label[for="edit-tags-tagify"]')->click();
    $this->assertJsCondition('document.activeElement === document.querySelector("#edit-tags").ghiTagify.tagify.DOM.input');
    $help = $this->assertSession()->elementExists('css', '#edit-replacement-article--description');
    $this->assertTrue($help->isVisible());
    $this->assertSession()->elementExists('css', '[data-ghi-tagify-replacement="replacement_article"] button')->click();
    $this->assertTrue($help->isVisible());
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
