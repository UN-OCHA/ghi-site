<?php

namespace Drupal\ghi_sections\Form;

use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Textfield;
use Drupal\ghi_form_elements\Form\NodeWizardBase;
use Drupal\ghi_sections\Entity\Section;
use Drupal\hpc_common\Helpers\TaxonomyHelper;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a wizard form for creating section nodes.
 */
class SectionWizard extends NodeWizardBase {

  /**
   * The section manager.
   *
   * @var \Drupal\ghi_sections\SectionManager
   */
  protected $sectionManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    /** @var static $instance */
    $instance = parent::create($container);
    $instance->sectionManager = $container->get('ghi_sections.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ghi_sections_wizard';
  }

  /**
   * {@inheritdoc}
   */
  protected function getBundle() {
    return Section::BUNDLE;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $node = NULL, string $base_object_type = 'plan') {
    $form = parent::buildForm($form, $form_state, $node);

    $base_object_types = $this->sectionManager->getAvailableBaseObjectTypes();
    $base_object_type = $base_object_types[$base_object_type] ?? NULL;
    if (!$base_object_type) {
      // Bail out if there are no base objects.
      $this->messenger()->addError($this->t('No base objects available to create a section.'));
      return $form;
    }
    $needs_year = $base_object_type->needsYearForDataRetrieval();
    // And also get the base object in case it has already been submitted.
    $base_object = $this->getSubmittedBaseObject($form_state);

    // Get the team options.
    $team_options = $this->getTeamOptions($form_state);
    if (empty($team_options)) {
      // Bail out if there are no teams.
      $this->messenger()->addError($this->t('No teams found. You must import teams before sections can be created.'));
      return $form;
    }

    // Define our steps.
    $steps = array_values(array_filter([
      'base_object',
      $needs_year ? 'year' : NULL,
      'tags',
      'team',
      'title',
    ]));

    // Find out in which step we currently are.
    $step = $form_state->get('step') ?: array_key_first($steps);
    $action = self::getActionFromFormState($form_state);

    // Do the step navigation.
    if ($action === 'back' && $step > 0) {
      $step--;
    }
    elseif ($action == 'next' && $step < count($steps)) {
      $step++;
    }
    $form_state->set('step', $step);

    // Select the base object.
    $form['base_object'] = [
      '#type' => 'entity_autocomplete',
      '#target_type' => 'base_object',
      // Generated labels include country lists; only the entity ID is stored.
      '#maxlength' => NULL,
      '#title' => $base_object_type->label(),
      '#description' => $base_object_type->id() === 'plan' ? $this->t('Search by name, short name, year, or country. Plans that already have a section are not listed.') : $this->t('Select a country for this section.'),
      '#default_value' => $base_object,
      '#selection_handler' => 'default',
      '#selection_settings' => [
        'target_bundles' => [$base_object_type->id()],
        'sort' => ['field' => 'name', 'direction' => 'ASC'],
      ],
      '#disabled' => $step > array_flip($steps)['base_object'],
      '#required' => TRUE,
    ];
    if ($base_object_type->id() === 'plan') {
      // The View owns Plan search fields, suggestion labels, and year ordering.
      $form['base_object']['#selection_handler'] = 'views';
      $form['base_object']['#selection_settings'] = [
        'view' => [
          'view_name' => 'plan_autocomplete',
          'display_name' => 'available_for_section',
          'arguments' => [],
        ],
      ];
    }

    $form['year'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Year'),
      '#description' => $this->t('Enter a year for this section'),
      '#default_value' => $form_state->getValue('year'),
      '#required' => TRUE,
      '#disabled' => $needs_year && $step > array_flip($steps)['year'],
      '#access' => $needs_year && $step >= array_flip($steps)['year'],
    ];

    $tags = $this->getEntityReferenceFieldItemList(Section::BUNDLE, 'field_tags', []);
    $form['tags'] = $this->getTagWidget()->formElement($tags, 0, [
      '#title' => $this->t('Tags'),
      '#description' => $this->t('Select existing tags or enter new tags. This controls the content that will be available.'),
    ], $form, $form_state);
    // Keep the widget's raw input across steps: new tags have no IDs to render
    // as referenced entities until the Section is saved.
    $form['tags']['#value_callback'] = [Textfield::class, 'valueCallback'];
    $form['tags']['#default_value'] = $form_state->getValue('tags', '[]');
    $form['tags']['#required'] = TRUE;
    $form['tags']['#disabled'] = $step > array_flip($steps)['tags'];
    $form['tags']['#access'] = $step >= array_flip($steps)['tags'];
    $form['tags']['#attached']['library'][] = 'ghi_form_elements/active_tags';
    $form['tags']['#element_validate'] = [[$this, 'validateTags']];

    // Add the team selector.
    $team_id = $form_state->getValue('team');
    if (!$form_state->hasValue('team')) {
      $user = $this->entityTypeManager->getStorage('user')->load($this->currentUser()->id());
      $user_team_id = $user?->hasField('field_team') ? $user->get('field_team')->target_id : NULL;
      if (!isset($team_options[$user_team_id])) {
        // Global team is taxonomy data, identified by its stored name.
        $user_team_id = TaxonomyHelper::loadTermByName('Global team', 'team')?->id();
      }
      $team_id = isset($team_options[$user_team_id]) ? $user_team_id : NULL;
    }
    $form['team'] = [
      '#type' => 'select',
      '#title' => $this->t('Team'),
      '#options' => $team_options,
      '#empty_value' => '',
      '#description' => $this->t('Select the team that will be responsible for this section.'),
      '#default_value' => $team_id,
      '#required' => TRUE,
      '#disabled' => $step > array_flip($steps)['team'],
      '#access' => $step >= array_flip($steps)['team'],
    ];

    // Set a title.
    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#description' => $this->t('Optional: Change the title for this section.'),
      '#maxlength' => $this->entityFieldManager->getFieldDefinitions('node', $this->getBundle())['title']->getSetting('max_length'),
      '#default_value' => $base_object ? $base_object->label() : NULL,
      '#required' => TRUE,
      '#access' => $step >= array_flip($steps)['title'],
    ];
    if ($needs_year) {
      $form['title']['#default_value'] .= ' ' . $form_state->getValue('year');
    }
    $form['actions'] = [
      '#type' => 'actions',
    ];

    if ($step > 0) {
      $form['actions']['back'] = [
        '#type' => 'button',
        '#value' => $this->t('Back'),
        '#limit_validation_errors' => array_filter([
          $step > array_flip($steps)['base_object'] ? ['base_object'] : NULL,
          $step > array_flip($steps)['tags'] ? ['tags'] : NULL,
          $needs_year && $step > array_flip($steps)['year'] ? ['year'] : NULL,
          $step > array_flip($steps)['team'] ? ['team'] : NULL,
        ]),
        '#ajax' => [
          'event' => 'click',
          'callback' => [static::class, 'updateAjax'],
          'wrapper' => $this->ajaxWrapperId,
        ],
      ];
    }

    if ($step < count($steps) - 1) {
      $form['actions']['next'] = [
        '#type' => 'button',
        '#button_type' => 'primary',
        '#value' => $this->t('Next'),
        '#ajax' => [
          'event' => 'click',
          'callback' => [static::class, 'updateAjax'],
          'wrapper' => $this->ajaxWrapperId,
        ],
      ];
    }
    else {
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#button_type' => 'primary',
        '#value' => $this->t('Create section'),
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);

    $action = self::getActionFromFormState($form_state);
    $base_object = $this->getSubmittedBaseObject($form_state);

    $year = $form_state->getValue('year');
    if ($action != 'back' && $base_object && (!$base_object->needsYear() || $year)) {
      $section = $this->sectionManager->loadSectionForBaseObject($base_object, $base_object->needsYear() ? $year : NULL);
      if ($section) {
        $arguments = [
          '@type' => strtolower($base_object->type->entity->label()),
          '@label' => $base_object->label(),
        ];
        if ($base_object->needsYear()) {
          $form_state->setErrorByName('year', $this->t('A section based on @type <em>@label</em> and year <em>@year</em> already exists.', $arguments + ['@year' => $year]));
        }
        else {
          $form_state->setErrorByName('base_object', $this->t('A section based on @type <em>@label</em> already exists.', $arguments));
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = array_intersect_key($form_state->getValues(), array_flip([
      'year',
      'tags',
      'team',
      'title',
    ]));

    $base_object = $this->getSubmittedBaseObject($form_state);

    // Entity reference field presave saves any new tags with the Section.
    $values['tags'] = $form_state->get('section_tags');

    // Clear the error messages.
    $this->messenger()->deleteAll();

    // Create and save the section.
    $section = $this->sectionManager->createSectionForBaseObject($base_object, $values);
    if ($section) {
      $this->messenger()->addStatus($this->t('Created @type for @title', [
        '@type' => $section->type->entity->label(),
        '@title' => $section->label(),
      ]));
    }

    $form_state->setRedirectUrl($section->toUrl());
  }

  /**
   * Get the submitted base object.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state object.
   *
   * @return \Drupal\ghi_base_objects\Entity\BaseObjectInterface|null
   *   The base object if one has been submitted already.
   */
  private function getSubmittedBaseObject(FormStateInterface $form_state) {
    $target_id = $form_state->getValue('base_object');
    return $target_id ? $this->entityTypeManager->getStorage('base_object')->load($target_id) : NULL;
  }

  /**
   * Validates tag input using the edit widget and field constraints.
   *
   * @param array $element
   *   The tag element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state object.
   * @param array $form
   *   The complete form.
   */
  public function validateTags(array &$element, FormStateInterface $form_state, array &$form): void {
    if (!$element['#access']) {
      return;
    }
    $form_state->set('section_tags', []);
    $value = $form_state->getValue('tags');
    try {
      $input = is_string($value) ? json_decode($value, TRUE, 512, JSON_THROW_ON_ERROR) : NULL;
    }
    catch (\JsonException) {
      $input = NULL;
    }
    if (!is_array($input) || !array_is_list($input)) {
      $form_state->setError($element, $this->t('The selected tags are invalid. Please select or enter the tags again.'));
      return;
    }
    // The widget accepts existing IDs or names for new tags, not arbitrary
    // JSON shapes. Check those before handing the input to its converter.
    foreach ($input as $item) {
      $valid = is_array($item) && (isset($item['entity_id'])
        ? filter_var($item['entity_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== FALSE
        : isset($item['value']) && is_string($item['value']) && trim($item['value']) !== '');
      if (!$valid) {
        $form_state->setError($element, $this->t('The selected tags are invalid. Please select or enter the tags again.'));
        return;
      }
    }

    $values = $this->getTagWidget()->massageFormValues($value, $form, $form_state);
    $tags = $this->getEntityReferenceFieldItemList(Section::BUNDLE, 'field_tags', $values);
    $tags->filterEmptyItems();
    if ($tags->isEmpty()) {
      $form_state->setError($element, $this->t('Select or create at least one tag.'));
      return;
    }
    foreach ($tags->validate() as $violation) {
      $form_state->setError($element, $violation->getMessage());
    }
    foreach ($tags->referencedEntities() as $tag) {
      if ($tag->isNew()) {
        foreach ($tag->validate() as $violation) {
          $form_state->setError($element, $violation->getMessage());
        }
      }
    }
    $form_state->set('section_tags', $tags->getValue());
  }

  /**
   * Gets the tag widget configured for editing Sections.
   *
   * @return \Drupal\Core\Field\WidgetInterface
   *   The tag widget.
   */
  private function getTagWidget(): WidgetInterface {
    return $this->entityTypeManager->getStorage('entity_form_display')->load('node.section.default')->getRenderer('field_tags');
  }

}
