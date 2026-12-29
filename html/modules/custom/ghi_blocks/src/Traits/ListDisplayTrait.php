<?php

namespace Drupal\ghi_blocks\Traits;

use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_form_elements\Helpers\FormElementHelper;

/**
 * Provides display settings and theme suggestions for collections.
 */
trait ListDisplayTrait {

  /**
   * Selects presentation after item selection, grouping and access checks.
   */
  protected function applyListDisplay(array $list, array $display): array {
    $columns = match ($display['display_style'] ?? NULL) {
      'stacked' => 1,
      'two_columns' => 2,
      'three_columns' => 3,
      default => NULL,
    };
    if ($columns) {
      $list['#theme'] .= '__compact';
      // Replace the original list context so the theme's plugin-specific
      // item_list suggestions do not override the compact template.
      $list['#context'] = [
        'columns' => $columns,
        'show_thumbnails' => !empty($display['show_thumbnails']),
      ];
    }
    return $list;
  }

  /**
   * Adds layout options to the display step of a block form.
   */
  protected function addCompactListSettings(array $form, FormStateInterface $form_state): array {
    $form['display_style'] = [
      '#type' => 'select',
      '#title' => $this->t('Display style'),
      '#options' => [
        'default' => $this->t('Original layout'),
        'stacked' => $this->t('Compact list'),
        'two_columns' => $this->t('Compact list (2 columns)'),
        'three_columns' => $this->t('Compact list (3 columns)'),
      ],
      '#default_value' => $this->getDefaultFormValueFromFormState($form_state, 'display_style') ?? 'default',
      '#required' => TRUE,
    ];
    $selector = FormElementHelper::getStateSelector($form, ['display_style']);
    $form['show_thumbnails'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show thumbnails'),
      '#description' => $this->t('Items without an image will show a placeholder.'),
      '#default_value' => $this->getDefaultFormValueFromFormState($form_state, 'show_thumbnails') ?? FALSE,
      '#states' => [
        'visible' => [
          ':input[name="' . $selector . '"]' => ['!value' => 'default'],
        ],
      ],
    ];
    return $form;
  }

}
