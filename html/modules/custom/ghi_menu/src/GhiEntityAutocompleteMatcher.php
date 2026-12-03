<?php

namespace Drupal\ghi_menu;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Tags;
use Drupal\Core\Entity\EntityAutocompleteMatcherInterface;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ghi_content\Entity\Article;
use Drupal\ghi_content\Entity\ContentBase;
use Drupal\ghi_form_elements\Helpers\AutocompleteSuggestion;
use Drupal\ghi_sections\Entity\SectionNodeInterface;
use Drupal\ghi_subpages\Entity\SubpageNodeInterface;

/**
 * Matcher class to get autocompletion results for entity reference.
 */
class GhiEntityAutocompleteMatcher implements EntityAutocompleteMatcherInterface {

  use StringTranslationTrait;

  /**
   * Original entity autocomplete matcher.
   *
   * @var \Drupal\Core\Entity\EntityAutocompleteMatcherInterface
   */
  protected $entityAutocompleteMatcher;

  /**
   * The entity reference selection handler plugin manager.
   *
   * @var \Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface
   */
  protected $selectionManager;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Public constructor.
   *
   * @param \Drupal\Core\Entity\EntityAutocompleteMatcherInterface $entity_autocomplete_matcher
   *   The original entity autocomplete matcher service.
   * @param \Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface $selection_manager
   *   The entity reference selection handler plugin manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   */
  public function __construct(EntityAutocompleteMatcherInterface $entity_autocomplete_matcher, SelectionPluginManagerInterface $selection_manager, EntityTypeManagerInterface $entity_type_manager) {
    $this->entityAutocompleteMatcher = $entity_autocomplete_matcher;
    $this->selectionManager = $selection_manager;
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public function getMatches($target_id, $selection_handler, $selection_settings, $string = '') {
    if ($target_id !== 'node') {
      $matches = $this->entityAutocompleteMatcher->getMatches($target_id, $selection_handler, $selection_settings, $string);
      if ($target_id === 'base_object' && $matches) {
        $ids = array_map(fn ($match) => EntityAutocomplete::extractEntityIdFromAutocompleteInput($match['value']), $matches);
        $entities = $this->entityTypeManager->getStorage($target_id)->loadMultiple(array_filter($ids));
        foreach ($matches as &$match) {
          $id = EntityAutocomplete::extractEntityIdFromAutocompleteInput($match['value']);
          if (isset($entities[$id]) && $entities[$id]->bundle() === 'plan') {
            // Country and year context belongs in the suggestion, not the
            // reference displayed after selection or on a later wizard step.
            $match['value'] = EntityAutocomplete::getEntityLabels([$entities[$id]]);
          }
        }
        unset($match);
      }
      return $matches;
    }
    $matches = [];
    if (!isset($string)) {
      return $matches;
    }
    // Enhance default title searches without changing configured Views or
    // custom selection handlers, or the handler used to validate references.
    if (in_array($selection_handler, ['default', 'default:node'], TRUE)) {
      $selection_handler = 'ghi_node_title:node';
    }
    // Get the matches with different limits based on type of referenced entity.
    /** @var \Drupal\node\Plugin\EntityReferenceSelection\NodeSelection $handler */
    $handler = $this->selectionManager->getInstance($selection_settings + [
      'target_type' => $target_id,
      'handler' => $selection_handler,
    ]);
    $match_operator = !empty($selection_settings['match_operator']) ? $selection_settings['match_operator'] : 'CONTAINS';
    $entity_labels = $handler->getReferenceableEntities($string, $match_operator, 100);

    // Customize the labels used in autocomplete.
    foreach ($entity_labels as $bundle => $values) {
      $node_type = $this->entityTypeManager->getStorage('node_type')->load($bundle);
      $entities = $this->entityTypeManager->getStorage('node')->loadMultiple(array_keys($values));
      foreach ($values as $entity_id => $label) {
        $entity = $entities[$entity_id];
        // Views may return decorated labels. Use the node title so selecting
        // through different handlers produces the same reference value.
        $label = $entity->getTitle();
        $metadata = [$this->t('Type: @type', ['@type' => $node_type->label()])];
        if ($entity instanceof Article) {
          $tags = array_map(fn ($term) => $term->label(), $entity->getTags(TRUE));
          if ($tags) {
            $metadata[] = $this->t('Tags: @tags', ['@tags' => implode(', ', $tags)]);
          }
        }
        elseif ($entity instanceof SubpageNodeInterface) {
          if ($parent = $entity->getParentBaseNode()) {
            $metadata[] = $this->t('Section: @section', ['@section' => $parent->label()]);
          }
        }

        if ($entity instanceof EntityPublishedInterface && !$entity->isPublished()) {
          $metadata[] = $this->t('Status: @status', ['@status' => $this->t('Unpublished')]);
        }
        $custom_label = AutocompleteSuggestion::label($label, $metadata);

        if (($entity instanceof SectionNodeInterface || $entity instanceof ContentBase) && $entity->isProtected()) {
          $custom_label = new FormattableMarkup('<span class="protected">@label</span>', [
            '@label' => $custom_label,
          ]);
        }

        // Create a sanitized key.
        $key = "$label ($entity_id)";
        $key = preg_replace('/\s\s+/', ' ', str_replace("\n", '', trim(Html::decodeEntities(strip_tags($key)))));
        $key = Tags::encode($key);
        $matches[] = ['value' => $key, 'label' => (string) $custom_label];
      }
    }
    return $matches;
  }

}
