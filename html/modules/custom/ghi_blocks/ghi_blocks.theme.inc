<?php

/**
 * @file
 * Preprocess hooks and general purpose theme related functions for GHI Blocks.
 */

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\ghi_blocks\Helpers\GlobalMapHelper;
use Drupal\ghi_blocks\Plugin\ConfigurationContainerItem\DocumentLink;
use Drupal\ghi_blocks\Plugin\ConfigurationContainerItem\Link;
use Drupal\ghi_sections\Entity\SectionNodeInterface;

/**
 * Applies the item suggestion after core has prepared the list entries.
 */
function ghi_blocks_preprocess_item_list__compact(array &$variables): void {
  foreach ($variables['items'] as &$item) {
    $item['value']['#theme'] .= '__compact';
    $item['value']['#show_thumbnail'] = $variables['context']['show_thumbnails'];
  }
}

/**
 * Prepares link boxes, including the original layout's image and title limit.
 */
function ghi_blocks_preprocess_link_box(array &$variables): void {
  // Cluster logframe links supply their own icon and title.
  if (!$variables['image_style']) {
    return;
  }
  $compact = $variables['theme_hook_original'] === 'link_box__compact';
  if (!$compact) {
    $variables['title'] = Unicode::truncate($variables['title'], Link::TITLE_MAX_LENGTH);
  }
  if ($variables['image_fid'] && (!$compact || $variables['show_thumbnail'])) {
    $file = File::load($variables['image_fid']);
    if ($file) {
      $variables['image'] = $compact ? ghi_blocks_compact_thumbnail($file, $variables['image_style']) : [
        '#theme' => 'ghi_image',
        '#responsive_image_style' => \Drupal::entityTypeManager()->getStorage('responsive_image_style')->load($variables['image_style']),
        '#url' => $file->getFileUri(),
        '#cache' => ['tags' => $file->getCacheTags()],
      ];
    }
  }
}

/**
 * Makes the full link title the destination in compact lists.
 */
function ghi_blocks_preprocess_link_box__compact(array &$variables): void {
  $variables['heading'] = ghi_blocks_compact_link($variables['title'], $variables['link']['#url']);
  $variables['metadata'] = $variables['description'];
  $variables['thumbnail'] = $variables['image'];
}

/**
 * Prepares the document title, date and shared download button.
 */
function ghi_blocks_preprocess_document_link_box(array &$variables): void {
  $document = $variables['document']['#document'];
  $variables['title'] = $document['title'];
  $variables['meta'] = $variables['document']['#date'];
  $compact = $variables['theme_hook_original'] === 'document_link_box__compact';
  if (!$compact) {
    $variables['title'] = Unicode::truncate($variables['title'], DocumentLink::TITLE_MAX_LENGTH, TRUE, TRUE);
  }
  $variables['button'] = [
    '#theme' => 'document_link_button',
    '#document' => $document,
    '#compact' => $compact,
  ];
}

/**
 * Links a single download directly and groups language choices in a dropdown.
 */
function ghi_blocks_preprocess_document_link_box__compact(array &$variables): void {
  $element = $variables['document'];
  $title = $variables['title'];
  $date = $variables['meta'];
  $files = $element['#document']['file_details'];
  if (count($files) === 1) {
    $link = ghi_blocks_build_document_download_link(reset($files), array_key_first($files));
    $variables['heading'] = ghi_blocks_compact_link($title ?: $link['#title'], $link['#url']);
    $variables['metadata'] = ['#plain_text' => implode(' | ', array_filter([$date, $link['#title']]))];
  }
  else {
    $variables['heading'] = ['#plain_text' => $title];
    $variables['metadata'] = $date ? [['#plain_text' => $date]] : [];
    // Common Design creates the toggle only for the first child of a wrapper.
    $variables['metadata'][] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['ghi-compact-list__downloads']],
      'button' => $variables['button'],
    ];
  }
  $variables['show_thumbnail'] = $element['#show_thumbnail'];
  $variables['thumbnail'] = $variables['show_thumbnail'] && $element['#image_fid'] ? ghi_blocks_compact_thumbnail(File::load($element['#image_fid']), DocumentLink::RESPONSIVE_IMAGE_STYLE) : [];
}

/**
 * Preserves access hints and URL options while replacing button styling.
 */
function ghi_blocks_compact_link(string $title, Url $url, ?string $document_title = NULL): array {
  $url = clone $url;
  $attributes = $url->getOption('attributes') ?? [];
  $attributes['class'] = array_diff($attributes['class'] ?? [], ['cd-button', 'read-more', 'external']);
  if ($url->isExternal()) {
    $attributes['class'][] = 'ghi-compact-list__external';
  }
  if ($document_title) {
    $attributes['aria-label'] = $document_title . ' — ' . $title;
  }
  if (($attributes['target'] ?? '') === '_blank') {
    $attributes['aria-label'] = ($attributes['aria-label'] ?? $title) . ' ' . t('(opens in a new tab)');
  }
  $url->setOption('attributes', $attributes);
  return [
    '#type' => 'link',
    '#title' => $title,
    '#url' => $url,
  ];
}

/**
 * Prepares language choices and a default label for document dropdowns.
 */
function ghi_blocks_preprocess_document_link_button(array &$variables): void {
  $document = $variables['document'];
  $variables['download_links'] = [];
  $filetypes = [];
  foreach ($document['file_details'] as $language => $file) {
    $link = ghi_blocks_build_document_download_link($file, $language);
    $filetypes[] = $link['#filetype'];
    $variables['download_links'][] = $variables['compact'] ? ghi_blocks_compact_link($link['#title'], $link['#url'], $document['title']) : $link;
  }
  $shared_filetype = count(array_unique($filetypes)) === 1 ? reset($filetypes) : NULL;
  $variables['button_label'] ??= match ($shared_filetype) {
    'HTML' => t('Visit external site'),
    NULL, '' => t('Download'),
    default => t('Download @filetype', ['@filetype' => $shared_filetype]),
  };
}

/**
 * Preprocess a generic map.
 */
function ghi_blocks_preprocess_map(&$variables, bool $attach_map_settings = TRUE) {
  $outer_classes = [
    'map-wrapper-outer',
    'map-wrapper-' . $variables['chart_id'],
  ];
  $variables['attributes'] = new Attribute(['class' => $outer_classes]);
  if (!$attach_map_settings) {
    return;
  }
  $variables['#attached']['drupalSettings']['map_config'] = GlobalMapHelper::getGlobalMapSettings();
  $variables['#attached']['drupalSettings']['mapbox'] = GlobalMapHelper::getMapboxConfig();
}

/**
 * Preprocess a plan overview map.
 */
function ghi_blocks_preprocess_plan_overview_map(&$variables) {
  ghi_blocks_preprocess_map($variables, FALSE);
}

/**
 * Preprocess a modal for the plan overview map element.
 */
function ghi_blocks_preprocess_plan_overview_map_modal(&$variables) {
  foreach ($variables['items'] as &$item) {
    // Make sure the values are markup objects or strings.
    if (!empty($item['label']) && is_string($item['label'])) {
      $item['label'] = Markup::create($item['label']);
    }
    if (!empty($item['value']) && is_string($item['value'])) {
      $item['value'] = Markup::create($item['value']);
    }
  }
}

/**
 * Preprocess a plan attachment map.
 */
function ghi_blocks_preprocess_plan_attachment_map(&$variables) {
  ghi_blocks_preprocess_map($variables, FALSE);

  if (!empty($variables['attachment_switcher'])) {
    $variables['attributes']['class'][] = Html::getClass('has-attachment-switcher');
  }
  $variables['attachment_select'] = $variables['attachment_switcher'] ?? '';
  $variables['map_attributes'] = new Attribute([
    'class' => [
      'plan-attachment-map-wrapper',
      'pane-' . $variables['chart_id'],
      $variables['map_type'],
    ],
    'data-attachment-id' => $variables['attachment']?->id(),
  ]);
}

/**
 * Preprocess an operational presence map.
 */
function ghi_blocks_preprocess_plan_operational_presence_map(&$variables) {
  ghi_blocks_preprocess_map($variables, FALSE);
  if (!empty($variables['view_switcher'])) {
    $variables['attributes']['class'][] = Html::getClass('has-view-switcher');
  }
  if (!empty($variables['object_switcher'])) {
    $variables['attributes']['class'][] = Html::getClass('has-object-switcher');
  }
  $variables['view_select'] = $variables['view_switcher'] ?? '';
  $variables['object_select'] = $variables['object_switcher'] ?? '';
}

/**
 * Preprocess a plan cluster contacts block.
 */
function ghi_blocks_preprocess_plan_cluster_contacts(&$variables) {
  foreach ($variables['contacts'] as $key => $contact) {
    /** @var \Drupal\ghi_plans\ApiObjects\Contact $contact */
    $variables['contacts'][$key] = $contact->toArray();
  }
}

/**
 * Build a download link render array for documents.
 *
 * @param array $document
 *   The document array, containing target url and additional meta data.
 * @param string $language
 *   The language label to use for the link.
 *
 * @return mixed[]
 *   A render array.
 */
function ghi_blocks_build_document_download_link(array $document, $language = NULL) {
  $path = parse_url($document['target_url'], PHP_URL_PATH) ?? '';
  $filetype = strtoupper(!empty($document['filetype']) ? $document['filetype'] : pathinfo($path, PATHINFO_EXTENSION));
  $attributes = [];
  if ($filetype && $filetype !== 'HTML') {
    $attributes['download'] = basename($path);
  }
  $attributes['target'] = '_blank';

  $link_title = implode(' | ', array_filter([
    $language ?: 'English',
    $filetype,
    !empty($document['filesize']) && $filetype !== 'HTML' ? ByteSizeMarkup::create($document['filesize']) : NULL,
  ]));
  return [
    '#type' => 'link',
    '#title' => $link_title,
    '#url' => Url::fromUri($document['target_url'], ['attributes' => $attributes]),
    '#filetype' => $filetype,
  ];
}

/**
 * Preprocess an ajax switcher element.
 *
 * @see \Drupal\ghi_blocks\Form\AjaxSwitcherForm
 * @see \Drupal\ghi_blocks\Controller\AjaxBlockController
 */
function ghi_blocks_preprocess_ajax_switcher(&$variables) {
  $element_key = $variables['element_key'];
  $options = $variables['options'];
  $plugin_id = $variables['plugin_id'];
  $block_uuid = $variables['block_uuid'];
  $uri = $variables['uri'];
  $query = $variables['query'];
  $ajax = $variables['ajax'];
  $preview_state_token = $variables['preview_state_token'];
  $default_value = $variables['default_value'];
  $variables['ajax_switcher'] = \Drupal::formBuilder()->getForm('\Drupal\ghi_blocks\Form\AjaxSwitcherForm', $element_key, $plugin_id, $block_uuid, $options, $default_value, $uri, $query, $ajax, $preview_state_token);
}

/**
 * Preprocess a section switcher element.
 *
 * @see \Drupal\ghi_blocks\Plugin\Block\Menu\SectionSwitcher
 */
function ghi_blocks_preprocess_section_switcher(&$variables) {
  /** @var \Drupal\ghi_sections\Entity\SectionNodeInterface[] $sections */
  $sections = $variables['sections'];
  /** @var \Drupal\ghi_sections\Entity\SectionNodeInterface $current_section */
  $current_section = $variables['current_section'];

  $options = [];

  // We have 3 levels of disambiguation. In order to do that, we first need to
  // collect the normal short labels and the longer labels.
  // @see \Drupal\ghi_sections\Entity\Section::getSectionSwitcherOption().
  $labels = [];
  $labels_long = [];

  // Make sure we really only have section nodes here.
  $sections = array_filter($sections, function ($section) {
    return $section instanceof SectionNodeInterface;
  });

  // Assemble the labels and long labels so that we know in the next step
  // whether we have to disambiguate or not.
  foreach ($sections as $key => $section) {
    $option = $section->getSectionSwitcherOption();
    $labels[$key] = $option['label'];
    $labels_long[$key] = $option['label_long'];
  }

  // Now assemble the actual section switcher options.
  foreach ($sections as $key => $section) {
    if (empty($labels[$key])) {
      continue;
    }
    $option = $section->getSectionSwitcherOption();
    $label = $option['label'];

    // Do the disambiguation if necessary.
    if (count(array_keys($labels, $label)) > 1 && !empty($option['label_long'])) {
      // We need to use the long label to distinguish non-unique labels.
      $label = $option['label_long'];
    }
    if (count(array_keys($labels_long, $label)) > 1 && !empty($option['label_full'])) {
      // We need to use the full label to distinguish non-unique long labels.
      $label = $option['label_full'];
    }

    // Create the actual select option as a list item value.
    if ($current_section->id() == $section->id()) {
      $option_value = [
        '#markup' => $label,
        '#wrapper_attributes' => ['class' => ['active']],
      ];
      $variables['title'] = $section->getSectionSwitcherTitle();
    }
    else {
      $option_value = $section->toLink($label)->toRenderable();
    }
    $options[$key] = $option_value;
  }

  $variables['item_list'] = count($options) > 1 ? [
    '#theme' => 'item_list',
    '#items' => $options,
  ] : NULL;
}

/**
 * Preprocess a year switcher element.
 *
 * @see \Drupal\ghi_blocks\Traits\HomepageBlockTrait::buildHomepageYearSwitcher()
 */
function ghi_blocks_preprocess_year_switcher(&$variables) {
  $variables['title'] = $variables['current_year'];
  $variables['item_list'] = [
    '#theme' => 'item_list',
    '#items' => $variables['years'],
  ];
}

/**
 * Preprocess a plan status element.
 */
function ghi_blocks_preprocess_plan_status(&$variables) {
  $variables['status'] = Html::getClass($variables['status']);
}

/**
 * Preprocess a dropdown element.
 */
function ghi_blocks_preprocess_ghi_dropdown(&$variables) {
  $variables['dropdown_id'] = Html::getUniqueId('ghi-dropdown');
}

/**
 * Preprocess a message element.
 */
function ghi_blocks_preprocess_ghi_message(&$variables) {
  $variables['type'] = $variables['type'] ?? 'info';
}
