<?php

namespace Drupal\Tests\ghi_menu\FunctionalJavascript;

use Behat\Mink\Element\NodeElement;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\menu_link_content\MenuLinkContentInterface;
use Drupal\system\Entity\Menu;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests branch checkbox changes through the native menu form and save handler.
 */
#[Group('ghi_menu')]
class MenuBranchToggleTest extends WebDriverTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['menu_ui', 'menu_item_extras', 'ghi_menu'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Menu::create(['id' => 'branch-test', 'label' => 'Branch test'])->save();
    $this->drupalLogin($this->drupalCreateUser(['administer menu']));
  }

  /**
   * Tests modifiers, protected inputs and normal saving.
   */
  public function testBranchChanges(): void {
    $parent = $this->createMenuLink('Parent', FALSE, '', -10);
    $child = $this->createMenuLink('Child', FALSE, $parent->getPluginId());
    $grandchild = $this->createMenuLink('Grandchild', TRUE, $child->getPluginId());
    $other = $this->createMenuLink('Other branch', FALSE, '', 10);
    $other_child = $this->createMenuLink('Other child', TRUE, $other->getPluginId());
    $this->drupalGet('/admin/structure/menu/manage/branch-test');

    $this->getCheckbox($parent)->click();
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertTrue($this->getCheckbox($grandchild)->isChecked());
    $this->altClick($parent);
    $this->assertFalse($this->getCheckbox($grandchild)->isChecked());
    $this->altClick($parent);
    $this->assertTrue($this->getCheckbox($child)->isChecked());
    $this->assertTrue($this->getCheckbox($grandchild)->isChecked());

    // Applying a branch edits the form without immediately saving the links.
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $this->assertFalse($storage->loadUnchanged($parent->id())->isEnabled());
    $this->assertFalse($storage->loadUnchanged($child->id())->isEnabled());

    $this->getCheckbox($child)->click();
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertTrue($this->getCheckbox($grandchild)->isChecked());

    // A non-editable checkbox must never be changed by a convenience control.
    $child_selector = json_encode($this->getCheckboxSelector($child));
    $this->getSession()->executeScript("document.querySelector($child_selector).disabled = true;");
    $this->altClick($parent);
    $this->altClick($parent);
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertTrue($this->getCheckbox($grandchild)->isChecked());
    $this->getSession()->executeScript("document.querySelector($child_selector).disabled = false;");
    $this->altClick($parent);
    $this->altClick($parent);
    $this->assertTrue($this->getCheckbox($child)->isChecked());
    $this->assertFalse($this->getCheckbox($other)->isChecked());
    $this->assertTrue($this->getCheckbox($other_child)->isChecked());
    $this->assertSession()->elementNotExists('css', '[data-menu-branch-toggle-apply]');

    $this->getSession()->getPage()->pressButton('Save');
    foreach ([$parent, $child, $grandchild, $other_child] as $link) {
      $this->assertTrue($storage->loadUnchanged($link->id())->isEnabled());
    }
    $this->assertFalse($storage->loadUnchanged($other->id())->isEnabled());
  }

  /**
   * Tests that reverting checkbox changes restores a quiet, unchanged form.
   */
  public function testRevertedChanges(): void {
    $parent = $this->createMenuLink('Parent', FALSE, '', -10);
    $child = $this->createMenuLink('Child', FALSE, $parent->getPluginId());
    $grandchild = $this->createMenuLink('Grandchild', FALSE, $child->getPluginId());
    $this->drupalGet('/admin/structure/menu/manage/branch-test');

    $this->getCheckbox($parent)->click();
    $this->assertFalse($this->getCheckbox($grandchild)->isChecked());
    $this->getCheckbox($parent)->click();

    $this->altClick($parent);
    $this->assertTrue($this->getCheckbox($grandchild)->isChecked());
    $this->altClick($parent);
    foreach ([$parent, $child, $grandchild] as $link) {
      $this->assertFalse($this->getCheckbox($link)->isChecked());
    }
    $this->assertTrue($this->getSession()->evaluateScript('Array.from(document.querySelectorAll("#menu-overview input[type=checkbox]")).every((input) => input.checked === input.defaultChecked)'));
    $this->assertSession()->elementNotExists('css', '[data-menu-branch-toggle-feedback]');
    $this->assertSession()->elementNotExists('css', '.menu-branch-toggle__changed');
    $this->assertSession()->elementNotExists('css', '[data-menu-branch-toggle-apply]');
  }

  /**
   * Tests native Space shortcuts, including repeats and modifier release.
   */
  public function testKeyboardBranchChanges(): void {
    $parent = $this->createMenuLink('Parent', FALSE, '', -10);
    $child = $this->createMenuLink('Child', FALSE, $parent->getPluginId());
    $grandchild = $this->createMenuLink('Grandchild', FALSE, $child->getPluginId());
    $other = $this->createMenuLink('Other branch', FALSE, '', 10);
    $this->drupalGet('/admin/structure/menu/manage/branch-test');

    $this->pressSpace($parent);
    $this->assertTrue($this->getCheckbox($parent)->isChecked());
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertFalse($this->getCheckbox($grandchild)->isChecked());
    $this->pressSpace($parent);

    $this->pressSpace($parent, alt: TRUE, repeat: TRUE, release_alt_first: TRUE);
    foreach ([$parent, $child, $grandchild] as $link) {
      $this->assertTrue($this->getCheckbox($link)->isChecked());
    }
    $this->assertFalse($this->getCheckbox($other)->isChecked());
    $selector = json_encode($this->getCheckboxSelector($parent));
    $this->assertTrue($this->getSession()->evaluateScript("document.activeElement === document.querySelector($selector)"));

    $this->pressSpace($parent, alt: TRUE);
    foreach ([$parent, $child, $grandchild] as $link) {
      $this->assertFalse($this->getCheckbox($link)->isChecked());
    }

    $this->pressSpace($parent, alt: TRUE, shift: TRUE);
    foreach ([$parent, $child, $grandchild] as $link) {
      $this->assertTrue($this->getCheckbox($link)->isChecked());
    }
    $this->pressSpace($parent, alt: TRUE, repeat: TRUE, release_alt_first: TRUE, shift: TRUE);
    foreach ([$parent, $child, $grandchild] as $link) {
      $this->assertFalse($this->getCheckbox($link)->isChecked());
    }

    // Shift without Alt must still affect only the focused checkbox.
    $this->pressSpace($parent, shift: TRUE);
    $this->assertTrue($this->getCheckbox($parent)->isChecked());
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertFalse($this->getCheckbox($grandchild)->isChecked());
    $this->pressSpace($parent, shift: TRUE);

    // Keyboard activation must respect disabled descendants, just like clicks.
    $child_selector = json_encode($this->getCheckboxSelector($child));
    $this->getSession()->executeScript("document.querySelector($child_selector).disabled = true;");
    $this->pressSpace($parent, alt: TRUE);
    $this->assertTrue($this->getCheckbox($parent)->isChecked());
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertTrue($this->getCheckbox($grandchild)->isChecked());
    $this->assertFalse($this->getCheckbox($other)->isChecked());
  }

  /**
   * Tests Space metadata variants separately from native keyboard delivery.
   */
  public function testSpaceKeyMetadataVariants(): void {
    $parent = $this->createMenuLink('Parent', FALSE);
    $child = $this->createMenuLink('Child', FALSE, $parent->getPluginId());
    $this->drupalGet('/admin/structure/menu/manage/branch-test');
    $selector = json_encode($this->getCheckboxSelector($parent));
    $variants = [
      ['code' => '', 'key' => ' '],
      ['code' => '', 'key' => "\u{00A0}"],
      ['code' => 'Space', 'key' => 'Unidentified'],
      ['code' => '', 'key' => 'Spacebar'],
    ];
    foreach ($variants as $variant) {
      $metadata = json_encode($variant);
      foreach ([TRUE, FALSE] as $expected) {
        $prevented = $this->getSession()->evaluateScript(<<<JS
          (() => {
            const checkbox = document.querySelector($selector);
            const down = new KeyboardEvent('keydown', {...$metadata, bubbles: true, cancelable: true, altKey: true});
            const up = new KeyboardEvent('keyup', {...$metadata, bubbles: true, cancelable: true, altKey: false});
            checkbox.dispatchEvent(down);
            checkbox.dispatchEvent(up);
            return down.defaultPrevented && up.defaultPrevented;
          })()
          JS);
        $this->assertTrue($prevented);
        $this->assertSame($expected, $this->getCheckbox($parent)->isChecked());
        $this->assertSame($expected, $this->getCheckbox($child)->isChecked());
      }
    }
  }

  /**
   * Tests that unsaved keyboard reparenting determines branch membership.
   */
  public function testUnsavedHierarchy(): void {
    $parent = $this->createMenuLink('Parent', FALSE, '', -10);
    $child = $this->createMenuLink('Child', FALSE, $parent->getPluginId());
    $other = $this->createMenuLink('Other branch', FALSE, '', 10);
    $this->drupalGet('/admin/structure/menu/manage/branch-test');

    // Outdent the last child with the real tabledrag keyboard interaction.
    $handle = $this->getRow($child)->find('css', 'a.tabledrag-handle');
    $this->assertNotNull($handle);
    $handle->focus();
    $handle->keyDown(37);
    $handle->keyUp(37);
    $handle->blur();
    $this->assertCount(0, $this->getRow($child)->findAll('css', '.js-indentation'));
    $this->altClick($parent);
    $this->assertFalse($this->getCheckbox($child)->isChecked());
    $this->assertFalse($this->getCheckbox($other)->isChecked());

    $handle->focus();
    $handle->keyDown(39);
    $handle->keyUp(39);
    $handle->blur();
    $this->assertCount(1, $this->getRow($child)->findAll('css', '.js-indentation'));
    $this->getCheckbox($parent)->click();
    $this->altClick($parent);
    $this->assertTrue($this->getCheckbox($child)->isChecked());
    $this->assertFalse($this->getCheckbox($other)->isChecked());
  }

  /**
   * Creates a real menu link with the specified state and parent.
   */
  private function createMenuLink(string $title, bool $enabled, string $parent = '', int $weight = 0): MenuLinkContentInterface {
    $link = MenuLinkContent::create([
      'title' => $title,
      'menu_name' => 'branch-test',
      'link' => ['uri' => 'internal:/user'],
      'enabled' => $enabled,
      'parent' => $parent,
      'weight' => $weight,
    ]);
    $link->save();
    return $link;
  }

  /**
   * Returns a selector for the native form input.
   */
  private function getCheckboxSelector(MenuLinkContentInterface $link): string {
    return 'input[name="links[menu_plugin_id:' . $link->getPluginId() . '][enabled]"]';
  }

  /**
   * Returns the menu row containing the native input.
   */
  private function getRow(MenuLinkContentInterface $link): NodeElement {
    return $this->getCheckbox($link)->find('xpath', 'ancestor::tr');
  }

  /**
   * Returns the native Enabled checkbox.
   */
  private function getCheckbox(MenuLinkContentInterface $link): NodeElement {
    return $this->assertSession()->elementExists('css', $this->getCheckboxSelector($link));
  }

  /**
   * Sends a native Space key sequence to the focused checkbox.
   */
  private function pressSpace(MenuLinkContentInterface $link, bool $alt = FALSE, bool $repeat = FALSE, bool $release_alt_first = FALSE, bool $shift = FALSE): void {
    $selector = json_encode($this->getCheckboxSelector($link));
    $this->getSession()->executeScript("document.querySelector($selector).focus();");
    $actions = [];
    if ($shift) {
      $actions[] = ['type' => 'keyDown', 'value' => "\u{E008}"];
    }
    if ($alt) {
      $actions[] = ['type' => 'keyDown', 'value' => "\u{E00A}"];
    }
    $actions[] = ['type' => 'keyDown', 'value' => ' '];
    if ($repeat) {
      $actions[] = ['type' => 'keyDown', 'value' => ' '];
    }
    if ($alt && $release_alt_first) {
      $actions[] = ['type' => 'keyUp', 'value' => "\u{E00A}"];
    }
    $actions[] = ['type' => 'keyUp', 'value' => ' '];
    $session = $this->getSession()->getDriver()->getWebDriverSession();
    try {
      $session->postActions([
        'actions' => [
          ['type' => 'key', 'id' => 'branch-toggle-space', 'actions' => $actions],
        ],
      ]);
    }
    finally {
      $session->deleteActions();
    }
  }

  /**
   * Activates the checkbox with an Alt-modified click in the browser.
   */
  private function altClick(MenuLinkContentInterface $link): void {
    $checkbox = $this->getCheckbox($link);
    $checkbox->mouseOver();
    $session = $this->getSession()->getDriver()->getWebDriverSession();
    $session->postActions([
      'actions' => [
        [
          'type' => 'key',
          'id' => 'branch-toggle-alt',
          'actions' => [['type' => 'keyDown', 'value' => "\u{E00A}"]],
        ],
      ],
    ]);
    try {
      $session->element('xpath', $checkbox->getXpath())->click();
    }
    finally {
      $session->deleteActions();
    }
  }

}
