<?php

namespace Drupal\ghi_blocks_test\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_blocks\Plugin\Block\GHIBlockBase;

/**
 * Provides deterministic content for public JavaScript interaction tests.
 */
#[Block(
  id: 'ghi_blocks_frontend_interactions_test',
  admin_label: new TranslatableMarkup('Frontend interactions test'),
  category: new TranslatableMarkup('GHI Blocks Test'),
)]
class FrontendInteractionsTestBlock extends GHIBlockBase {

  /**
   * {@inheritdoc}
   */
  public function buildContent() {
    return [
      'tabs' => [
        '#theme' => 'tab_container',
        '#tabs' => [
          [
            'title' => 'Table',
            'items' => [
              '#type' => 'table',
              '#attributes' => ['id' => 'frontend-test-table'],
              '#header' => ['Name'],
              '#rows' => [['Alpha'], ['Bravo'], ['Charlie']],
              '#sortable' => TRUE,
              '#searchable' => TRUE,
              '#soft_limit' => 1,
            ],
          ],
          [
            'title' => 'Summary',
            'items' => ['#markup' => '<p>Summary content</p>'],
          ],
        ],
      ],
      'tooltip' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => 'Tooltip trigger',
        '#attributes' => [
          'id' => 'frontend-test-tooltip',
          'type' => 'button',
          'data-toggle' => 'tooltip',
          'data-tippy-content' => 'Tooltip content',
        ],
      ],
      'menu' => [
        '#markup' => '<div class="mega-menu"><div class="vertical-tabs__menu-item"><a href="#frontend-test-table">Menu item</a></div></div>',
      ],
      'toggle' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['frontend-test-toggle']],
        'button' => [
          '#type' => 'html_tag',
          '#tag' => 'button',
          '#value' => 'Toggle details',
          '#attributes' => [
            'type' => 'button',
            'class' => ['toggle'],
            'data-target-selector' => '.toggle-content',
            'data-parent-selector' => '.frontend-test-toggle',
          ],
        ],
        'content' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['toggle-content'], 'style' => 'display: none'],
          '#markup' => 'Toggle details content',
        ],
      ],
      // Exercise the real collapsible-article behavior without remote content.
      'article' => [
        '#markup' => '<div class="paragraph--type--sub-article" data-article-collapsible="true"><article class="gho-sub-article"><h2 class="gho-sub-article__title">Article</h2><div class="gho-sub-article__content"><div class="not-collapsible">Introduction</div><div>More article content</div></div></article></div>',
      ],
      '#attached' => [
        'library' => [
          'common_design_subtheme/gho-sub-article',
          'hpc_common/tooltip',
          'hpc_common/toggle',
          'ghi_menu/mega_menu',
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function getConfigurationDefaults() {
    return [];
  }

}
