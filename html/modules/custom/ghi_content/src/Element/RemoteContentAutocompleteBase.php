<?php

namespace Drupal\ghi_content\Element;

use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Textfield;
use Drupal\ghi_content\RemoteSource\RemoteSourceInterface;
use Drupal\ghi_content\Traits\RemoteElementTrait;

/**
 * Shared title/reference transport and validation for remote content selectors.
 *
 * Selected values remain "title (id)" in the input and become remote IDs during
 * validation. Concrete elements explicitly provide their type and interface.
 */
abstract class RemoteContentAutocompleteBase extends Textfield {

  use RemoteElementTrait;

  /**
   * Returns the remote content type used by source lookups and search routes.
   *
   * @return string
   *   The article or document content type.
   */
  abstract protected static function getContentType(): string;

  /**
   * Returns the interface required for the default content object.
   *
   * @return class-string<\Drupal\ghi_content\RemoteContent\RemoteContentInterface>
   *   The article or document content interface.
   */
  abstract protected static function getContentInterface(): string;

  /**
   * {@inheritdoc}
   */
  public function getInfo() {
    $info = parent::getInfo();
    $info['#maxlength'] = NULL;
    $info['#ghi_tagify_hide_description_when_selected'] = TRUE;
    $info['#attached']['library'][] = 'ghi_form_elements/autocomplete_suggestions';
    // Disable only when another layer processes and access-checks the default.
    $info['#process_default_value'] = TRUE;
    array_unshift($info['#process'], [static::class, 'processRemoteContentAutocomplete']);
    $info['#element_validate'] = [[static::class, 'validateRemoteContentAutocomplete']];
    $info['#value_callback'] = [static::class, 'valueCallback'];
    return $info;
  }

  /**
   * {@inheritdoc}
   */
  public static function valueCallback(&$element, $input, FormStateInterface $form_state) {
    if ($input === FALSE && !empty($element['#default_value']) && $element['#process_default_value']) {
      $content = $element['#default_value'];
      $interface = static::getContentInterface();
      if (!$content instanceof $interface) {
        throw new \InvalidArgumentException('The #default_value property has to be an instance of \\' . $interface . '.');
      }
      return $content->getTitle() . ' (' . $content->getId() . ')';
    }
    if ($input !== FALSE) {
      $source = self::getRemoteSourceInstance($element['#remote_source']);
      $id = $input;
      if (is_scalar($input)) {
        $id = EntityAutocomplete::extractEntityIdFromAutocompleteInput($input);
        if (!$id) {
          $id = static::matchRemoteContentByTitle($source, $input, $element, $form_state);
        }
      }
      $content = $source->getContent(static::getContentType(), $id);
      return $content ? $content->getTitle() . ' (' . $id . ')' : '';
    }
  }

  /**
   * Attaches the type-specific search route, or disables an unconfigured field.
   */
  public static function processRemoteContentAutocomplete(array &$element, FormStateInterface $form_state, array &$complete_form) {
    if (!empty($element['#remote_source'])) {
      $element['#autocomplete_route_name'] = 'ghi_content.remote.autocomplete_' . static::getContentType();
      $element['#autocomplete_route_parameters'] = ['remote_source' => $element['#remote_source']];
    }
    else {
      $element['#disabled'] = TRUE;
    }
    return $element;
  }

  /**
   * Converts a selected reference or unambiguous title to the stored remote ID.
   */
  public static function validateRemoteContentAutocomplete(array &$element, FormStateInterface $form_state, array &$complete_form) {
    $value = NULL;
    if (!empty($element['#value'])) {
      // Preserve already validated values supplied by GET form rebuilds.
      if (is_array($element['#value'])) {
        $value = $element['#value'];
      }
      else {
        $input = trim($element['#value'], ' "');
        $value = EntityAutocomplete::extractEntityIdFromAutocompleteInput($input);
        if ($value === NULL) {
          $source = self::getRemoteSourceInstance($element['#remote_source']);
          $value = static::matchRemoteContentByTitle($source, $input, $element, $form_state);
        }
      }
    }
    $form_state->setValueForElement($element, $value);
  }

  /**
   * Resolves a unique title, preferring an exact match over substring matches.
   *
   * @return int|string|null
   *   The matching remote ID, or NULL after assigning a form error.
   */
  protected static function matchRemoteContentByTitle(RemoteSourceInterface $source, $input, array &$element, FormStateInterface $form_state) {
    $items = static::getContentType() === 'article' ? $source->searchArticlesByTitle($input) : $source->searchDocumentsByTitle($input);
    $exact = array_filter($items, static fn ($item) => $item->getTitle() === $input);
    if (count($exact) === 1) {
      return reset($exact)->getId();
    }
    if (count($items) === 1) {
      return reset($items)->getId();
    }
    $params = [
      '%value' => $input,
      '@value' => $input,
      '@entity_type_plural' => static::getContentType() === 'article' ? t('Articles') : t('Documents'),
    ];
    if (!$items) {
      $form_state->setError($element, t('There are no @entity_type_plural matching "%value".', $params));
    }
    else {
      $params['@id'] = reset($items)->getId();
      if (count($items) > 5) {
        $form_state->setError($element, t('Many @entity_type_plural are called %value. Specify the one you want by appending the id in parentheses, like "@value (@id)".', $params));
      }
      else {
        $references = array_map(static fn ($item) => $item->getTitle() . ' (' . $item->getId() . ')', $items);
        $params['%multiple'] = strip_tags(implode('", "', $references));
        $form_state->setError($element, t('Multiple @entity_type_plural match this reference "%value"; "%multiple". Specify the one you want by appending the id in parentheses, like "@value (@id)".', $params));
      }
    }
    return NULL;
  }

}
