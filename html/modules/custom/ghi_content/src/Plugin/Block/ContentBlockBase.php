<?php

namespace Drupal\ghi_content\Plugin\Block;

use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_blocks\Plugin\Block\GHIBlockBase;
use Drupal\ghi_content\RemoteContent\RemoteContentInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for Content block plugins.
 */
abstract class ContentBlockBase extends GHIBlockBase {

  /**
   * Invalidates a dependent choice only when its source reference changes.
   */
  public static function validateRemoteSelection(array &$element, FormStateInterface $form_state): void {
    $previous = $element['#default_value'] ?? NULL;
    if (!$previous instanceof RemoteContentInterface || $form_state->hasAnyErrors()) {
      return;
    }
    $value = $form_state->getValue($element['#parents']);
    $id_key = $element['#type'] === 'remote_article' ? 'article_id' : 'document_id';
    if (($value['remote_source'] ?? NULL) === $previous->getSource()->getPluginId() && (string) ($value[$id_key] ?? '') === (string) $previous->getId()) {
      return;
    }
    // Keep an explicit NULL in every form-state layer: removing the key would
    // allow the saved paragraph/chapter ID to be used as a fallback again.
    [$step, $field] = $element['#ghi_remote_selection_reset'];
    $form_state->setValue([$step, $field], NULL);
    $form_state->set(['storage', $step, $field], NULL);
    $temporary = $form_state->getTemporaryValue($step) ?? [];
    $temporary[$field] = NULL;
    $form_state->setTemporaryValue($step, $temporary);
    $form_state->set(['current_settings', $step, $field], NULL);
  }

  /**
   * The remote source service.
   *
   * @var \Drupal\ghi_content\RemoteSource\RemoteSourceInterface
   */
  protected $remoteSource;

  /**
   * The article manager.
   *
   * @var \Drupal\ghi_content\ContentManager\ArticleManager
   */
  protected $articleManager;

  /**
   * The document manager.
   *
   * @var \Drupal\ghi_content\ContentManager\DocumentManager
   */
  protected $documentManager;

  /**
   * The document article context service.
   *
   * @var \Drupal\ghi_content\Context\DocumentArticleContext
   */
  protected $documentArticleContext;

  /**
   * The renderer service.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);

    if (!empty($plugin_definition['remote_source'])) {
      /** @var \Drupal\ghi_content\RemoteSource\RemoteSourceManager $remote_source_manager */
      $remote_source_manager = $container->get('plugin.manager.remote_source');
      $instance->remoteSource = $remote_source_manager->createInstance($plugin_definition['remote_source']);
    }
    $instance->articleManager = $container->get('ghi_content.manager.article');
    $instance->documentManager = $container->get('ghi_content.manager.document');
    $instance->documentArticleContext = $container->get('ghi_content.document_article_context');
    $instance->renderer = $container->get('renderer');
    $instance->dateFormatter = $container->get('date.formatter');

    return $instance;
  }

  /**
   * Get the remote source for a block.
   */
  protected function getRemoteSource() {
    return $this->remoteSource;
  }

  /**
   * {@inheritdoc}
   */
  protected function supportsLazyLoading() {
    // Disable lazy loading to prevent issues with sub-articles. Lazy loading
    // on narrative content blocks is not very important anyway, due to the
    // small amount of API requests.
    return FALSE;
  }

}
