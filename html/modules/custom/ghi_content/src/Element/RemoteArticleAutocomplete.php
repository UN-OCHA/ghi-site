<?php

namespace Drupal\ghi_content\Element;

use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Attribute\FormElement;
use Drupal\ghi_content\RemoteContent\RemoteArticleInterface;

/**
 * Selects one remote article with the shared remote-content autocomplete.
 *
 * Properties:
 * - #default_value: A RemoteArticleInterface object.
 * - #process_default_value: FALSE when another layer checks the default value.
 * - #ghi_tagify_hide_description_when_selected: FALSE to keep field guidance.
 * - #ghi_tagify_replacement: Opt in to explicit replacement controls.
 */
#[FormElement('remote_article_autocomplete')]
class RemoteArticleAutocomplete extends RemoteContentAutocompleteBase {

  /**
   * {@inheritdoc}
   */
  protected static function getContentType(): string {
    return 'article';
  }

  /**
   * {@inheritdoc}
   */
  protected static function getContentInterface(): string {
    return RemoteArticleInterface::class;
  }

  /**
   * Retains the public process callback used by existing forms.
   */
  public static function processRemoteArticleAutocomplete(array &$element, FormStateInterface $form_state, array &$complete_form) {
    return static::processRemoteContentAutocomplete($element, $form_state, $complete_form);
  }

  /**
   * Retains the public validation callback used by existing forms.
   */
  public static function validateRemoteArticleAutocomplete(array &$element, FormStateInterface $form_state, array &$complete_form) {
    static::validateRemoteContentAutocomplete($element, $form_state, $complete_form);
  }

  /**
   * Extracts the reference ID using Drupal's standard autocomplete parser.
   */
  public static function extractArticleIdFromAutocompleteInput($input) {
    return EntityAutocomplete::extractEntityIdFromAutocompleteInput($input);
  }

}
