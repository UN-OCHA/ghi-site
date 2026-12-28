<?php

namespace Drupal\ghi_gho\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Ajax\AjaxFormHelperTrait;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormElementHelper;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Security\Attribute\TrustedCallback;
use Drupal\Core\Url;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_gho\HomepagePublication;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Changes a publication decision through a CSRF-protected confirmation.
 */
class GhoYearPublicationForm extends ConfirmFormBase {

  use AjaxFormHelperTrait;

  /**
   * Constructs the publication confirmation form.
   */
  public function __construct(protected EntityTypeManagerInterface $entityTypeManager, protected HomepagePublication $homepagePublication, protected Connection $database, protected TimeInterface $requestTimeService, protected CsrfTokenGenerator $csrfToken) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('entity_type.manager'), $container->get('ghi_gho.homepage_publication'), $container->get('database'), $container->get('datetime.time'), $container->get('csrf_token'));
  }

  /**
   * The year being changed.
   */
  protected GhoYear $year;

  /**
   * The requested publication status.
   */
  protected bool $publish;

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ghi_gho_publication_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->publish
      ? $this->t('Publish GHO @year?', ['@year' => $this->year->label()])
      : $this->t('Unpublish GHO @year?', ['@year' => $this->year->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->publish
      ? $this->t('Eligible GHO plans and figures will become public.')
      : $this->t('GHO-backed plans and figures for this year will no longer be public.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    if ($this->getRequest()->query->has('destination')) {
      return Url::fromUserInput($this->getRedirectDestination()->get());
    }
    return Url::fromRoute('entity.gho_year.canonical', ['gho_year' => $this->year->id()]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?GhoYear $gho_year = NULL, bool $publish = TRUE) {
    $this->year = $gho_year;
    $this->publish = $publish;
    $form = parent::buildForm($form, $form_state);
    // Validation rebuilds generate fresh IDs. The AJAX helper must target the
    // same form in the open dialog when replacing it with validation errors.
    $form['#id'] = Html::getId($this->getFormId());
    $form['#attributes']['data-drupal-selector'] = $form['#id'];
    $form['#attached']['library'][] = 'ghi_gho/admin';
    // The GHO change always applies, even without a frontpage block to preview.
    $heading_id = Html::getUniqueId('ghi-gho-outcome-heading');
    $form['result'] = [
      '#type' => 'container',
      '#weight' => 15,
      '#attributes' => ['class' => ['ghi-gho-confirm__result']],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $publish ? $this->t('After publishing') : $this->t('After unpublishing'),
        '#attributes' => ['id' => $heading_id],
      ],
      'effect' => $form['description'] + [
        '#prefix' => '<p class="ghi-gho-confirm__effect">',
        '#suffix' => '</p>',
      ],
    ];
    unset($form['description']);

    $homepages = $this->homepagePublication->getHomepages();
    $homepage = $homepages[(int) $gho_year->id()] ?? NULL;
    $block = $this->homepagePublication->getDefaultBlock();
    $published = $block ? $this->homepagePublication->getPublishedYears() : [];
    // Signed hidden values preserve the settings being confirmed without
    // persisting form state during GET requests. Recheck them on submission.
    $snapshot = Json::encode([
      'revision_id' => $gho_year->getRevisionId(),
      'publish' => $publish,
      'homepage' => $this->getHomepageSnapshot($homepage, $block),
      'published_years' => $published,
    ]);
    $form['publication_snapshot'] = ['#type' => 'hidden', '#default_value' => $snapshot];
    $form['publication_snapshot_token'] = ['#type' => 'hidden', '#default_value' => $this->csrfToken->get($snapshot)];
    $form['homepage_summary'] = [
      '#type' => 'item',
      '#title' => $this->t('Homepage container @year', ['@year' => $gho_year->label()]),
      '#wrapper_attributes' => ['class' => ['ghi-gho-confirm__summary']],
      'status' => [
        '#type' => 'component',
        '#component' => 'ghi_gho:publication-status',
        '#props' => [
          'state' => $homepage ? ($homepage->isPublished() ? 'published' : 'draft') : 'missing',
          'label' => (string) ($homepage ? ($homepage->isPublished() ? $this->t('Published', [], ['context' => 'GHO publication']) : $this->t('Draft')) : $this->t('Not available')),
        ],
      ],
    ];
    if ($homepage) {
      if ($homepage->isPublished() !== $publish) {
        $can_change = $homepage->access('update') && $homepage->get('status')->access('edit');
        $form['change_homepage_status'] = [
          '#type' => 'checkbox',
          '#title' => $publish ? $this->t('Also publish the @year homepage container', ['@year' => $gho_year->label()]) : $this->t('Also unpublish the @year homepage container', ['@year' => $gho_year->label()]),
          '#default_value' => FALSE,
          '#disabled' => !$can_change,
          '#description' => $can_change
            ? ($publish ? $this->t('Makes this year available in the homepage year switcher.') : $this->t('Removes this year from the homepage year switcher.'))
            : $this->t('You do not have permission to change this homepage container’s publication status.'),
        ];
      }
    }
    if ($block) {
      $can_edit = $block['variant']->access('update');
      if ($publish && $homepage && $block['year'] !== (int) $gho_year->id()) {
        $form['make_default'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Make @year the frontpage’s default year', ['@year' => $gho_year->label()]),
          '#default_value' => FALSE,
          '#disabled' => !$can_edit || (!$homepage->isPublished() && empty($can_change)),
          '#description' => $can_edit ? ($homepage->isPublished() ? '' : $this->t('Requires publishing the homepage container.')) : $this->t('You need permission to edit the frontpage layout to change its default year.'),
        ];
        if (!$form['make_default']['#disabled'] && !$homepage->isPublished()) {
          $form['make_default']['#states']['disabled'] = [':input[name="change_homepage_status"]' => ['checked' => FALSE]];
        }
      }
      if (!$publish && $block['year'] === (int) $gho_year->id()) {
        $options = [];
        foreach ($homepages as $year => $container) {
          if ($container->isPublished() && $year !== (int) $gho_year->id()) {
            $options[$year] = $year;
          }
        }
        $form['replacement_year'] = [
          '#type' => 'select',
          '#title' => $this->t('Frontpage default after unpublishing'),
          '#options' => $options,
          '#empty_option' => $this->t('Leave the configured default unchanged'),
          '#default_value' => '',
          '#disabled' => !$can_edit || !$options,
          '#description' => !$can_edit ? $this->t('You need permission to edit the frontpage layout to change its default year.') : ($options ? '' : $this->t('No other published homepages are available.')),
        ];
      }
    }
    // Chips describe the saved state. Only the live outcome reflects choices
    // made below, so selecting an option never looks like a completed change.
    $matches_default = $block && $block['year'] === (int) $gho_year->id();
    $can_match = isset($form['make_default']) && !$form['make_default']['#disabled'];
    $match_status = $matches_default ? 'success' : ($can_match ? 'warning' : 'danger');
    $match_label = $matches_default ? $this->t('Matches the GHO year.') : ($can_match ? $this->t('Can be changed to match the GHO year below.') : $this->t('Cannot be changed to match the GHO year here.'));
    $form['frontpage_summary'] = [
      '#type' => 'item',
      '#title' => $this->t('Frontpage default year'),
      '#wrapper_attributes' => ['class' => ['ghi-gho-confirm__summary']],
      'status' => [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $block ? ($block['year'] ?: $this->t('Latest published homepage container')) : $this->t('Not available'),
        '#attributes' => [
          'class' => ['gin-status', 'gin-status--' . $match_status],
          'title' => $match_label,
        ],
      ],
    ];
    if ($block) {
      $current_year = $this->homepagePublication->resolveDisplayedYear($block['year'], $published);
      if ($block['year'] && $current_year && $current_year !== $block['year']) {
        // The saved default can belong to a different year than the GHO
        // being confirmed. Explain its fallback even if this GHO has no page.
        $years = ['@current' => $current_year, '@default' => $block['year']];
        $form['frontpage_summary']['#description']['current'] = [
          '#type' => 'html_tag',
          '#tag' => 'div',
          '#value' => isset($homepages[$block['year']])
            ? $this->t('Currently showing @current because the @default homepage is unpublished.', $years)
            : $this->t('Currently showing @current because no published homepage is available for @default.', $years),
        ];
      }
      $form['result']['frontpage'] = $this->buildFrontpageOutcome($form, $block['year'], $published, $current_year, $heading_id);
      $form['#after_build'][] = '::updateFrontpageOutcome';
    }
    if (!$matches_default && !$can_match) {
      $form['frontpage_summary']['#description']['availability'] = [
        '#markup' => match (TRUE) {
          !$block => $this->t('The frontpage year setting is not available here.'),
          !$homepage => $this->t('No homepage container is available for @year.', ['@year' => $gho_year->label()]),
          !$publish => $this->t('This year cannot be made the frontpage default while unpublishing it.'),
          default => $this->t('You do not have permission to make this year the frontpage default.'),
        },
      ];
    }
    // Containers group related controls visually without changing their flat
    // submitted names, which validation and the AJAX states depend on.
    if (isset($form['homepage_summary'])) {
      $form['homepage_options'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Frontpage and Operations menu'),
        '#weight' => 10,
        '#attributes' => ['class' => ['ghi-gho-confirm__options', 'fieldgroup']],
      ];
      foreach ([
        'homepage' => ['homepage_summary', 'change_homepage_status'],
        'frontpage' => ['frontpage_summary', 'make_default', 'replacement_year'],
      ] as $group => $fields) {
        if (!array_intersect_key($form, array_flip($fields))) {
          continue;
        }
        $form['homepage_options'][$group] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['ghi-gho-confirm__group', 'ghi-gho-confirm__group--' . $group]],
        ];
        foreach ($fields as $field) {
          if (isset($form[$field])) {
            $form['homepage_options'][$group][$field] = $form[$field];
            unset($form[$field]);
          }
        }
      }
    }
    $form['revision_log'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Reason for this change'),
      '#required' => TRUE,
      '#rows' => 2,
      '#weight' => 5,
    ];
    $form['actions']['submit']['#value'] = $publish ? $this->t('Publish', [], ['context' => 'GHO publication']) : $this->t('Unpublish', [], ['context' => 'GHO publication']);
    if ($this->isAjax()) {
      $form['actions']['submit']['#ajax'] = ['callback' => '::ajaxSubmit'];
      $form['#after_build'][] = '::suppressFieldErrorSummaries';
    }
    return $form;
  }

  /**
   * Omits duplicate summaries for fields that display their own inline error.
   */
  public function suppressFieldErrorSummaries(array $form, FormStateInterface $form_state): array {
    foreach (['revision_log', 'change_homepage_status', 'make_default', 'replacement_year'] as $name) {
      $element = FormElementHelper::getElementByName($name, $form);
      if (!$element || !Element::isVisibleElement($element) || !empty($element['#error_no_message'])) {
        continue;
      }
      // Suppress summary links during error handling, then restore inline
      // messages at render time. General and hidden-field errors stay banners.
      $element['#error_no_message'] = TRUE;
      $element['#pre_render'][] = [static::class, 'restoreInlineError'];
      NestedArray::setValue($form, $element['#array_parents'], $element);
    }
    return $form;
  }

  /**
   * Restores inline messages after the error-summary handler has run.
   */
  #[TrustedCallback]
  public static function restoreInlineError(array $element): array {
    unset($element['#error_no_message']);
    return $element;
  }

  /**
   * Calculates the same frontpage outcome for preview and validation.
   *
   * @return array{int, int|null}
   *   The configured default and the year visitors would see.
   */
  private function resolveFrontpageOutcome(int $configured_year, array $published, bool $change_homepage, bool $make_default, int $replacement): array {
    $year = (int) $this->year->id();
    if ($change_homepage) {
      if ($this->publish) {
        $published[$year] = $year;
      }
      else {
        unset($published[$year]);
      }
    }
    $default = $make_default && isset($published[$year]) ? $year : ($replacement ?: $configured_year);
    return [$default, $this->homepagePublication->resolveDisplayedYear($default, $published)];
  }

  /**
   * Previews the displayed year for each permitted combination of choices.
   */
  private function buildFrontpageOutcome(array $form, int $configured_year, array $published, ?int $current_year, string $heading_id): array {
    $can_change_homepage = isset($form['change_homepage_status']) && !$form['change_homepage_status']['#disabled'];
    $can_make_default = isset($form['make_default']) && !$form['make_default']['#disabled'];
    $replacements = !empty($form['replacement_year']['#options']) && !$form['replacement_year']['#disabled'] ? array_keys($form['replacement_year']['#options']) : [];
    $outcomes = [];
    foreach ([0, 1] as $change_homepage) {
      foreach ([0, 1] as $make_default) {
        foreach (array_merge([''], $replacements) as $replacement) {
          [$default, $displayed] = $this->resolveFrontpageOutcome(
            $configured_year,
            $published,
            $change_homepage && $can_change_homepage,
            $make_default && $can_make_default,
            (int) $replacement,
          );
          $outcomes[$change_homepage . '|' . $make_default . '|' . $replacement] = (string) match (TRUE) {
            !$displayed => $this->t('No published homepage container will be available for the frontpage or Operations menu.'),
            $displayed !== $current_year => $this->t('The frontpage and Operations menu will show @year.', ['@year' => $displayed]),
            $default === $configured_year => $this->t('The frontpage and Operations menu will stay on @year.', ['@year' => $displayed]),
            // Making the current fallback permanent changes what happens
            // when the previous default or a newer homepage is published.
            !$configured_year => $this->t('@year will become the default. The frontpage and Operations menu will no longer switch to the latest published homepage automatically.', ['@year' => $default]),
            default => $this->t('@year will become the default. The frontpage and Operations menu won’t switch when the @previous homepage is published.', [
              '@year' => $default,
              '@previous' => $configured_year,
            ]),
          };
        }
      }
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $outcomes['0|0|'],
      '#outcomes' => $outcomes,
      '#attributes' => [
        'class' => ['ghi-gho-confirm__outcome'],
        'data-gho-publication-outcomes' => Json::encode($outcomes),
        'role' => 'status',
        'aria-labelledby' => $heading_id,
        'aria-live' => 'polite',
        'aria-atomic' => 'true',
      ],
      '#attached' => ['library' => ['ghi_gho/publication_confirmation']],
    ];
  }

  /**
   * Updates the initial summary after submitted values have been processed.
   */
  public function updateFrontpageOutcome(array $form, FormStateInterface $form_state): array {
    $key = (int) (bool) $form_state->getValue('change_homepage_status') . '|' . (int) (bool) $form_state->getValue('make_default') . '|' . $form_state->getValue('replacement_year', '');
    $outcome = &$form['result']['frontpage'];
    $outcome['#value'] = $outcome['#outcomes'][$key] ?? $outcome['#outcomes']['0|0|'];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $snapshot_value = (string) $form_state->getValue('publication_snapshot');
    if (!$this->csrfToken->validate((string) $form_state->getValue('publication_snapshot_token'), $snapshot_value)) {
      $form_state->setErrorByName('', $this->t('Reload this page before confirming publication.'));
      return;
    }
    $snapshot = Json::decode($snapshot_value);
    $entity = $this->entityTypeManager->getStorage('gho_year')->loadUnchanged($this->year->id());
    if (!$entity || $entity->getRevisionId() != $snapshot['revision_id'] || $snapshot['publish'] !== $this->publish) {
      $form_state->setErrorByName('', $this->t('The publication decision has changed. Reload this page before continuing.'));
    }
    $homepages = $this->homepagePublication->getHomepages();
    $homepage = $homepages[(int) $this->year->id()] ?? NULL;
    $block = $this->homepagePublication->getDefaultBlock();
    $change_homepage = (bool) $form_state->getValue('change_homepage_status');
    $make_default = (bool) $form_state->getValue('make_default');
    $replacement = $form_state->getValue('replacement_year');
    $settings_changed = $snapshot['homepage'] !== $this->getHomepageSnapshot($homepage, $block);
    // When the last replacement disappears, Form API disables the select
    // and discards its submitted value. Never silently drop that choice.
    if (!$replacement && !empty($form_state->getUserInput()['replacement_year'])) {
      $settings_changed = TRUE;
    }
    // Another editor may have changed a fallback without touching this
    // homepage or layout. Compare only the outcome of the selected options.
    if ($block && !$settings_changed) {
      $outcome = fn (array $years) => $this->resolveFrontpageOutcome($block['year'], $years, $change_homepage, $make_default, (int) $replacement);
      $settings_changed = !isset($snapshot['published_years']) || $outcome($snapshot['published_years']) !== $outcome($this->homepagePublication->getPublishedYears());
    }
    if ($settings_changed) {
      $form_state->setErrorByName('', $this->t('The homepage settings have changed. Reload this page before continuing.'));
    }
    if ($change_homepage && (!$homepage || $homepage->isPublished() === $this->publish || !$homepage->access('update') || !$homepage->get('status')->access('edit'))) {
      $form_state->setErrorByName('change_homepage_status', $this->t('You cannot change this homepage container’s publication status.'));
    }
    if (($make_default || $replacement) && (!$block || !$block['variant']->access('update'))) {
      $form_state->setErrorByName('', $this->t('You cannot change the frontpage’s default year.'));
    }
    if ($make_default && (!$this->publish || !$homepage || (!$homepage->isPublished() && !$change_homepage))) {
      $form_state->setErrorByName('make_default', $this->t('Publish the homepage container to make this year the frontpage default.'));
    }
    if ($replacement && ($this->publish || ($block['year'] ?? NULL) !== (int) $this->year->id() || (int) $replacement === (int) $this->year->id() || empty($homepages[$replacement]) || !$homepages[$replacement]->isPublished())) {
      $form_state->setErrorByName('replacement_year', $this->t('Choose another published homepage container as the default.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $transaction = $this->database->startTransaction();
    try {
      $messages = [$form_state->getValue('revision_log')];
      if ($form_state->getValue('change_homepage_status')) {
        $homepage = $this->homepagePublication->getHomepages()[(int) $this->year->id()];
        $this->publish ? $homepage->setPublished() : $homepage->setUnpublished();
        $homepage->setNewRevision(TRUE);
        $homepage->setRevisionUserId($this->currentUser()->id());
        $homepage->setRevisionCreationTime($this->requestTimeService->getRequestTime());
        $homepage->setRevisionLogMessage($form_state->getValue('revision_log'));
        $homepage->save();
        $messages[] = $this->publish ? (string) $this->t('Published the homepage container.') : (string) $this->t('Unpublished the homepage container.');
      }
      $default_year = $form_state->getValue('make_default') ? (int) $this->year->id() : (int) $form_state->getValue('replacement_year');
      if ($default_year) {
        $block = $this->homepagePublication->getDefaultBlock();
        $configuration = $block['component']->get('configuration');
        $configuration['hpc']['year'] = $default_year;
        $block['component']->setConfiguration($configuration);
        $block['variant']->save();
        $messages[] = (string) $this->t('Changed the frontpage default year to @year.', ['@year' => $default_year]);
      }
      $this->publish ? $this->year->setPublished() : $this->year->setUnpublished();
      $this->year->setRevisionLogMessage(implode("\n", $messages));
      $this->year->save();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    $this->messenger()->addStatus($this->t('Updated publication status for GHO @year.', ['@year' => $this->year->label()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Captures the saved settings being confirmed, without editor tempstores.
   */
  private function getHomepageSnapshot(?NodeInterface $homepage, ?array $block): array {
    return [
      'homepage' => $homepage ? [$homepage->id(), $homepage->getRevisionId(), $homepage->isPublished()] : NULL,
      'block' => $block ? [
        $block['variant']->id(), $block['component']->getUuid(),
        $block['year'], $block['fingerprint'],
      ] : NULL,
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function successfulAjaxSubmit(array $form, FormStateInterface $form_state) {
    $response = new AjaxResponse();
    $response->addCommand(new CloseModalDialogCommand());
    $response->addCommand(new RedirectCommand($this->getCancelUrl()->toString()));
    return $response;
  }

}
