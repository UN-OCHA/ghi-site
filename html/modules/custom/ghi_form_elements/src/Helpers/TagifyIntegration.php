<?php

namespace Drupal\ghi_form_elements\Helpers;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Tags;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_content\Entity\ContentBase;
use Drupal\ghi_content\RemoteContent\RemoteContentInterface;
use Drupal\ghi_plans\Entity\GoverningEntity;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_sections\Entity\SectionNodeInterface;
use Drupal\ghi_subpages\Entity\SubpageNodeInterface;

/**
 * Adds Tagify presentation while retaining the original Form API transport.
 */
final class TagifyIntegration {

  /**
   * Registers after-build without replacing the field widget's own callback.
   */
  public static function process(array $element, FormStateInterface $form_state, array &$complete_form): array {
    // WidgetBase supplies #after_build explicitly, overriding element defaults.
    $callback = [self::class, 'afterBuild'];
    if (!in_array($callback, $element['#after_build'] ?? [], TRUE)) {
      $element['#after_build'][] = $callback;
    }
    return $element;
  }

  /**
   * Prepares initialized elements, including disabled fields and AJAX rebuilds.
   */
  public static function afterBuild(array $element, FormStateInterface $form_state): array {
    // Link widgets also use entity autocomplete, but accept URLs and anchors.
    $supported_target = in_array($element['#target_type'] ?? NULL, ['node', 'base_object', 'taxonomy_term']);
    if (isset($element['#link_type']) || !empty($element['#attributes']['data-autocomplete-first-character-blacklist']) || !$supported_target && !isset($element['#remote_source'])) {
      return $element;
    }
    $json = $element['#type'] === 'entity_autocomplete_tagify';
    $include_type = count($element['#selection_settings']['target_bundles'] ?? []) !== 1;
    $multiple = $json ? ($element['#cardinality'] ?? -1) !== 1 : !empty($element['#tags']);
    $value = $element['#value'] ?? '';
    $items = [];
    if ($json) {
      $values = is_string($value) ? json_decode($value, TRUE) : [];
      foreach (is_array($values) ? $values : [] as $item) {
        if (!is_array($item) || isset($item['entity_id']) && !is_scalar($item['entity_id']) || isset($item['value']) && !is_scalar($item['value'])) {
          continue;
        }
        $entity = !empty($item['entity_id']) ? \Drupal::entityTypeManager()->getStorage($element['#target_type'])->load($item['entity_id']) : NULL;
        $items[] = $entity ? self::entityItem($entity, $include_type) : [
          'value' => (string) ($item['value'] ?? ''),
          'title' => (string) ($item['value'] ?? ''),
          'metadata' => [],
        ];
      }
    }
    elseif (is_string($value) && $value !== '') {
      foreach ($multiple ? Tags::explode($value) : [$value] as $reference) {
        $id = EntityAutocomplete::extractEntityIdFromAutocompleteInput($reference);
        if ($id && isset($element['#target_type'])) {
          $entity = \Drupal::entityTypeManager()->getStorage($element['#target_type'])->load($id);
          if ($entity) {
            $items[] = self::entityItem($entity, $include_type) + ['reference' => $multiple ? Tags::encode($reference) : $reference];
            continue;
          }
        }
        elseif ($id && !empty($element['#remote_source'])) {
          $content = $element['#default_value'] ?? NULL;
          if (!$content instanceof RemoteContentInterface || (string) $content->getId() !== (string) $id) {
            $source = \Drupal::service('plugin.manager.remote_source')->createInstance($element['#remote_source']);
            $content = $element['#type'] === 'remote_article_autocomplete' ? $source->getArticle($id) : $source->getDocument($id);
          }
          if ($content) {
            $items[] = self::remoteItem($content) + ['reference' => $reference];
            continue;
          }
        }
        $items[] = [
          'value' => $reference,
          'title' => $reference,
          'reference' => $multiple ? Tags::encode($reference) : $reference,
          'metadata' => [],
        ];
      }
    }
    $fixed_ids = array_map('strval', $element['#ghi_tagify_fixed_ids'] ?? []);
    if ($fixed_ids) {
      $element['#element_validate'][] = [self::class, 'validateFixedTags'];
    }
    foreach ($items as &$item) {
      $item['readonly'] = in_array((string) $item['value'], $fixed_ids, TRUE);
    }
    unset($item);
    $replacement = NULL;
    if (!empty($element['#ghi_tagify_replacement']) && isset($element['#remote_source']) && !$multiple) {
      $article = $element['#type'] === 'remote_article_autocomplete';
      $replacement = [
        'confirm' => $element['#ghi_tagify_replacement']['confirm'] ?? 'inline',
        'replaceLabel' => (string) ($article ? t('Replace article') : t('Replace document')),
        'currentLabel' => (string) ($article ? t('Current article') : t('Current document')),
        'confirmLabel' => (string) ($article ? t('Select this article') : t('Select this document')),
      ];
    }
    $classes = $element['#attributes']['class'] ?? [];
    // Neither core jQuery UI nor the contrib behavior should bind a second UI.
    $element['#attributes']['class'] = array_values(array_diff($classes, ['form-autocomplete', 'tagify-widget']));
    $element['#attributes']['data-ghi-tagify'] = Json::encode([
      'transport' => $json ? 'json' : 'core',
      'multiple' => $multiple,
      'cardinality' => $json ? ($element['#cardinality'] ?? -1) : ($multiple ? -1 : 1),
      'create' => !empty($element['#autocreate']),
      'items' => $items,
      'fixedIds' => $fixed_ids,
      'hideDescriptionWhenSelected' => !empty($element['#ghi_tagify_hide_description_when_selected']),
      'restoreSelection' => isset($element['#remote_source']),
      'replacement' => $replacement,
    ]);
    if ($json) {
      $element['#attached']['library'] = array_values(array_diff($element['#attached']['library'] ?? [], [
        'tagify/default',
        'tagify/gin',
        'tagify/claro',
      ]));
    }
    $element['#maxlength'] = NULL;
    $element['#description_display'] = 'after';
    $element['#attached']['library'][] = 'ghi_form_elements/tagify';
    return $element;
  }

  /**
   * Accepts existing exposed-filter links that contain JSON tag selections.
   */
  public static function exposedFilterValueCallback(array &$element, $input, FormStateInterface $form_state) {
    if (is_string($input) && str_starts_with($input, '[')) {
      $items = json_decode($input, TRUE);
      if (is_array($items) && array_is_list($items)) {
        $ids = [];
        foreach ($items as $item) {
          if (!is_array($item) || !isset($item['entity_id']) || !is_scalar($item['entity_id'])) {
            return $input;
          }
          $ids[] = $item['entity_id'];
        }
        $entities = \Drupal::entityTypeManager()->getStorage($element['#target_type'])->loadMultiple($ids);
        if (count($entities) === count(array_unique($ids))) {
          return EntityAutocomplete::getEntityLabels($entities);
        }
      }
    }
    return EntityAutocomplete::valueCallback($element, $input, $form_state);
  }

  /**
   * Retains inherited tags even when a client submits a forged removal.
   */
  public static function validateFixedTags(array &$element, FormStateInterface $form_state): void {
    $values = $form_state->getValue($element['#parents']) ?: [];
    if (!is_array($values)) {
      return;
    }
    $ids = array_column($values, 'target_id');
    foreach ($element['#ghi_tagify_fixed_ids'] as $id) {
      if (!in_array($id, $ids)) {
        $values[] = ['target_id' => $id];
      }
    }
    $form_state->setValueForElement($element, $values);
  }

  /**
   * Builds safe, structured display data shared by searches and initial values.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The referenced entity.
   * @param bool $include_type
   *   Whether the selector can offer different node bundles.
   *
   * @return array
   *   The title, reference ID and display metadata.
   */
  public static function entityItem(EntityInterface $entity, bool $include_type = TRUE): array {
    $entity = \Drupal::service('entity.repository')->getTranslationFromContext($entity);
    $label = $entity->access('view label') ? $entity->label() : (string) t('- Restricted access -');
    $metadata = [];
    $protected = FALSE;
    if ($entity->access('view label')) {
      if ($entity->getEntityTypeId() === 'node') {
        if ($include_type) {
          $metadata[] = [
            'label' => (string) t('Type'),
            'values' => [$entity->type->entity->label()],
          ];
        }
        if ($entity instanceof ContentBase) {
          $tags = array_map(fn ($term) => $term->label(), $entity->getTags(TRUE));
          if ($tags) {
            $metadata[] = [
              'label' => (string) t('Tags'),
              'values' => array_values(array_unique($tags)),
              'chips' => TRUE,
            ];
          }
        }
        if ($entity instanceof SubpageNodeInterface && ($parent = $entity->getParentBaseNode())) {
          $metadata[] = ['label' => (string) t('Section'), 'values' => [$parent->label()]];
        }
        if ($entity instanceof EntityPublishedInterface && !$entity->isPublished()) {
          $metadata[] = ['label' => (string) t('Status'), 'values' => [(string) t('Unpublished')]];
        }
        $protected = ($entity instanceof SectionNodeInterface || $entity instanceof ContentBase) && $entity->isProtected();
      }
      elseif ($entity instanceof GoverningEntity && ($plan = $entity->getPlan())) {
        $metadata[] = ['label' => (string) t('Plan'), 'values' => [$plan->label()]];
      }
      elseif ($entity instanceof Plan) {
        $countries = array_map(fn ($country) => $country->label(), $entity->getCountries() ?? []);
        if ($countries) {
          $metadata[] = ['label' => (string) t('Countries'), 'values' => array_values($countries)];
        }
        if ($entity->getYear()) {
          $metadata[] = ['label' => (string) t('Year'), 'values' => [(string) $entity->getYear()]];
        }
      }
    }
    return [
      'value' => (string) $entity->id(),
      'entity_id' => (string) $entity->id(),
      'title' => (string) $label,
      'label' => (string) $label,
      'metadata' => $metadata,
      'protected' => $protected,
    ];
  }

  /**
   * Builds remote metadata without changing the selected reference value.
   */
  public static function remoteItem(RemoteContentInterface $content): array {
    $tags = array_values(array_unique(array_merge($content->getContentSpaceTags() ?? [], $content->getContentTags() ?? [])));
    return [
      'value' => (string) $content->getId(),
      'title' => $content->getTitle(),
      'metadata' => $tags ? [['label' => (string) t('Tags'), 'values' => $tags, 'chips' => TRUE]] : [],
    ];
  }

}
