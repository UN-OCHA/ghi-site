<?php

namespace Drupal\Tests\ghi_blocks\FunctionalJavascript;

use Drupal\layout_builder\Plugin\SectionStorage\OverridesSectionStorage;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests anonymous frontend controls with production and development assets.
 */
#[Group('ghi_blocks')]
class FrontendInteractionsTest extends BlockUiBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'menu_link_content',
    'menu_item_extras',
    'ghi_blocks_test',
    'ghi_menu',
  ];

  /**
   * Tests tabs, expansion controls, filtering, tooltips and menu setup.
   */
  public function testAnonymousFrontendInteractions(): void {
    $component = new SectionComponent($this->container->get('uuid')->generate(), 'content', [
      'id' => 'ghi_blocks_frontend_interactions_test',
      'label' => '<none>',
      'label_display' => FALSE,
      'provider' => 'ghi_blocks_test',
    ]);
    $node = $this->createNode(['status' => TRUE]);
    $node->get(OverridesSectionStorage::FIELD_NAME)->setValue([new Section('layout_onecol', [], [$component])]);
    $node->save();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    foreach ([TRUE, FALSE] as $aggregate) {
      $this->config('system.performance')->set('js.preprocess', $aggregate)->save();
      // Separate page-cache entries so each request uses its own asset mode.
      $this->drupalGet($node->toUrl(), ['query' => ['asset_mode' => (int) $aggregate]]);
      $assert_session = $this->assertSession();
      $this->failOnJavaScriptErrors();
      $assert_session->elementExists('css', $aggregate ? 'script[src*="/js/js_"]' : 'script[src*="/js/block.settings.js"]');

      $table_tab = $assert_session->elementExists('css', '.tab-details[data-tab-index="0"]');
      $summary_tab = $assert_session->elementExists('css', '.tab-details[data-tab-index="1"]');
      $this->assertTrue($table_tab->isVisible());
      $this->assertFalse($summary_tab->isVisible());
      $assert_session->elementExists('css', '.tab-navigation[data-tab-index="1"]')->click();
      $this->assertTrue($summary_tab->isVisible());
      $this->assertFalse($table_tab->isVisible());
      $this->getSession()->reload();
      $this->assertTrue($assert_session->elementExists('css', '.tab-details[data-tab-index="1"]')->isVisible());
      $assert_session->elementExists('css', '.tab-navigation[data-tab-index="0"]')->click();

      $last_row = $assert_session->elementExists('css', '#frontend-test-table tbody tr:last-child');
      $this->assertFalse($last_row->isVisible());
      $expand_table = $assert_session->waitForElementVisible('css', '.expand-table');
      $this->assertNotNull($expand_table);
      $expand_table->click();
      $this->assertNotNull($assert_session->waitForElementVisible('css', '#frontend-test-table tbody tr:last-child'));
      $this->assertFalse($expand_table->isVisible());
      $assert_session->elementExists('css', '#frontend-test-table.expanded');

      $search = $assert_session->elementExists('css', '.table-search-input');
      $search->setValue('Bravo');
      $this->assertFalse($last_row->isVisible());
      $this->assertTrue($assert_session->elementExists('css', '#frontend-test-table tbody tr:nth-child(2)')->isVisible());
      $search->setValue('');
      $this->assertTrue($last_row->isVisible());

      $expand_article = $assert_session->waitForElementVisible('css', '.expand-collapsible');
      $this->assertNotNull($expand_article);
      $expand_article->click();
      $assert_session->elementExists('css', '.gho-sub-article__content > .collapsible.expanded');
      $this->assertFalse($expand_article->isVisible());
      $assert_session->elementExists('css', '.collaps-collapsible')->click();
      $this->assertNotNull($assert_session->waitForElementVisible('css', '.expand-collapsible'));
      // Collapse scrolls back to the article title before removing this class.
      $assert_session->waitForElementRemoved('css', '.gho-sub-article__content > .collapsible.expanded');

      $assert_session->elementExists('css', '.mega-menu a[data-cd-toggler="true"]');
      $toggle_content = $assert_session->elementExists('css', '.toggle-content');
      $this->assertFalse($toggle_content->isVisible());
      $assert_session->elementExists('css', '.frontend-test-toggle button')->click();
      $this->assertNotNull($assert_session->waitForElementVisible('css', '.toggle-content'));

      $assert_session->elementExists('css', '#frontend-test-tooltip')->focus();
      $this->assertNotNull($assert_session->waitForElementVisible('css', '[role="tooltip"]'));
      $assert_session->elementTextContains('css', '[role="tooltip"]', 'Tooltip content');
      $this->failOnJavaScriptErrors();
    }
  }

}
