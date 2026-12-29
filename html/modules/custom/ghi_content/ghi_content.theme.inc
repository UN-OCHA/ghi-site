<?php

/**
 * @file
 * Contains theme preprocess functions.
 */

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Template\Attribute;

/**
 * Implements hook_preprocess().
 */
function ghi_content_preprocess_article_collection_cards(&$variables) {
  if ($variables['theme_hook_original'] === 'article_collection_cards__compact') {
    ghi_content_prepare_compact_articles($variables);
    return;
  }

  $view_builder = \Drupal::entityTypeManager()->getViewBuilder('node');
  $featured = $variables['options']['featured'] ?? [];
  $items = [];
  $subkey = 0;
  foreach ($variables['articles'] as $article) {
    /** @var \Drupal\node\NodeInterface $article */
    $entity_view = $view_builder->view($article, 'grid');
    $items[$subkey]['content'][] = [
      'content' => $entity_view,
      'attributes' => new Attribute([
        'class' => [
          in_array($article->id(), $featured) ? 'featured' : NULL,
        ],
      ]),
    ];
    if (count($items[$subkey]) == $variables['options']['columns']) {
      $subkey++;
    }
  }

  $variables['items'] = $items;
}

/**
 * Implements hook_preprocess().
 */
function ghi_content_preprocess_article_collection_table(&$variables) {
  if ($variables['theme_hook_original'] === 'article_collection_table__compact') {
    ghi_content_prepare_compact_articles($variables);
  }
}

/**
 * Implements hook_preprocess().
 */
function ghi_content_preprocess_related_articles_cards(&$variables) {
  if ($variables['theme_hook_original'] === 'related_articles_cards__compact') {
    ghi_content_prepare_compact_articles($variables);
    return;
  }

  $view_builder = \Drupal::entityTypeManager()->getViewBuilder('node');
  $items = [];
  foreach ($variables['articles'] as $article) {
    /** @var \Drupal\node\NodeInterface $article */
    $items[] = $view_builder->view($article, 'card_summary');
  }

  $variables['list'] = $items;
}

/**
 * Implements hook_preprocess().
 */
function ghi_content_preprocess_related_sections(&$variables) {
  $view_builder = \Drupal::entityTypeManager()->getViewBuilder('node');
  $items = [];
  $subkey = 0;
  foreach ($variables['sections'] as $section) {
    /** @var \Drupal\node\NodeInterface $section */
    $entity_view = $view_builder->view($section, 'teaser');
    $items[$subkey]['content'][] = [
      'content' => $entity_view,
    ];
    if (count($items[$subkey]) == $variables['options']['columns']) {
      $subkey++;
    }
  }

  $variables['items'] = $items;
}

/**
 * Prepares selected articles for the shared compact entry component.
 */
function ghi_content_prepare_compact_articles(array &$variables): void {
  $repository = \Drupal::service('entity.repository');
  $formatter = \Drupal::service('date.formatter');
  $featured = $variables['options']['featured'] ?? [];
  $show_thumbnail = $variables['context']['show_thumbnails'];
  $variables['items'] = [];
  foreach ($variables['articles'] as $article) {
    /** @var \Drupal\ghi_content\Entity\Article $article */
    $article = $repository->getTranslationFromContext($article);
    $cache = CacheableMetadata::createFromObject($article);
    $thumbnail = [];
    if ($show_thumbnail) {
      $field = $article->getImage();
      $access = $field->access('view', NULL, TRUE);
      $cache->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $thumbnail = ghi_blocks_compact_thumbnail($field->entity);
      }
    }

    $heading = [
      '#type' => 'link',
      '#title' => $article->label(),
      '#url' => $article->toUrl(),
    ];
    // The title is always rendered, even when image access is denied.
    $cache->applyTo($heading);
    $variables['items'][] = [
      'heading' => $heading,
      'metadata' => $formatter->format($article->getCreatedTime(), 'custom', 'd M Y', 'UTC'),
      'thumbnail' => $thumbnail,
      'show_thumbnail' => $show_thumbnail,
      'featured' => in_array($article->id(), $featured),
    ];
  }
}
