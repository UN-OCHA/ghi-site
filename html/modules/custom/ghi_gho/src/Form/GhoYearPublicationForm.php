<?php

namespace Drupal\ghi_gho\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Ajax\AjaxFormHelperTrait;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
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
      ? $this->t('Eligible GHO plans and their figures will become available across public displays, totals and downloads.')
      : $this->t('GHO-backed plans for this year will be excluded from public displays, totals and downloads.');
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
    $form['description']['#prefix'] = '<p class="ghi-gho-confirm__effect">';
    $form['description']['#suffix'] = '</p>';
    $homepages = $this->homepagePublication->getHomepages();
    $homepage = $homepages[(int) $gho_year->id()] ?? NULL;
    $block = $this->homepagePublication->getDefaultBlock();
    // Signed hidden values preserve the settings being confirmed without
    // persisting form state during GET requests. Recheck them on submission.
    $snapshot = Json::encode([
      'revision_id' => $gho_year->getRevisionId(),
      'publish' => $publish,
      'homepage' => $this->getHomepageSnapshot($homepage, $block),
    ]);
    $form['publication_snapshot'] = ['#type' => 'hidden', '#default_value' => $snapshot];
    $form['publication_snapshot_token'] = ['#type' => 'hidden', '#default_value' => $this->csrfToken->get($snapshot)];
    if ($homepage) {
      $form['homepage_summary'] = [
        '#type' => 'item',
        '#title' => $this->t('Homepage container @year', ['@year' => $gho_year->label()]),
        '#markup' => $homepage->isPublished() ? $this->t('Published', [], ['context' => 'GHO publication']) : $this->t('Draft'),
      ];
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
      $form['frontpage_summary'] = [
        '#type' => 'item',
        '#title' => $this->t('Frontpage default year'),
        '#markup' => $block['year'] ?: $this->t('Latest published homepage container'),
      ];
      if ($publish && $homepage && $block['year'] !== (int) $gho_year->id()) {
        $form['make_default'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Make @year the frontpage’s default year', ['@year' => $gho_year->label()]),
          '#default_value' => FALSE,
          '#disabled' => !$can_edit || (!$homepage->isPublished() && empty($can_change)),
          '#description' => $can_edit ? ($homepage->isPublished() ? $this->t('Shows this year when visitors open the frontpage.') : $this->t('First select “Also publish the @year homepage container” above.', ['@year' => $gho_year->label()])) : $this->t('You need permission to edit the frontpage layout to change its default year.'),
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
        $form['default_warning'] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['ghi-gho-confirm__warning'], 'role' => 'status'],
          'message' => ['#markup' => $this->t('The frontpage is configured to default to @year. You can choose another published homepage container below.', ['@year' => $gho_year->label()])],
        ];
        $form['replacement_year'] = [
          '#type' => 'select',
          '#title' => $this->t('Frontpage default after unpublishing'),
          '#options' => $options,
          '#empty_option' => $this->t('Leave the configured default unchanged'),
          '#default_value' => '',
          '#disabled' => !$can_edit || !$options,
          '#description' => !$can_edit ? $this->t('You need permission to edit the frontpage layout to change its default year.') : ($options ? $this->t('If you also unpublish the homepage container and leave the default unchanged, the frontpage falls back to the latest published container.') : $this->t('No other published homepage containers are available. If you also unpublish this container, the frontpage will have no homepage container to display.')),
        ];
      }
    }
    // Containers group related controls visually without changing their flat
    // submitted names, which validation and the AJAX states depend on.
    if ($homepage || $block) {
      $form['homepage_options'] = [
        '#type' => 'container',
        '#weight' => 10,
        '#attributes' => ['class' => ['ghi-gho-confirm__options']],
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Homepage and frontpage')],
        'description' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => isset($form['change_homepage_status']) || isset($form['make_default']) || isset($form['replacement_year'])
            ? $this->t('Optional. These settings only change if you select an option below.')
            : $this->t('These settings are separate from GHO publication and will stay as shown.'),
        ],
      ];
      foreach ([
        'homepage' => ['homepage_summary', 'change_homepage_status'],
        'frontpage' => ['frontpage_summary', 'make_default', 'default_warning', 'replacement_year'],
      ] as $group => $fields) {
        if (!array_intersect_key($form, array_flip($fields))) {
          continue;
        }
        $form['homepage_options'][$group] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['ghi-gho-confirm__group']],
        ];
        foreach ($fields as $field) {
          if (isset($form[$field])) {
            $form['homepage_options'][$group][$field] = $form[$field];
            unset($form[$field]);
          }
        }
      }
      if (!$homepage) {
        $form['homepage_options']['homepage']['missing'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('No unique homepage container was found for @year. Its homepage settings cannot be changed here.', ['@year' => $gho_year->label()]),
        ];
      }
    }
    $form['revision_log'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Reason for this change'),
      '#required' => TRUE,
      '#rows' => 2,
      '#weight' => 5,
      '#description' => $this->t('Recorded in the revision history, together with any selected homepage changes.'),
    ];
    $form['actions']['submit']['#value'] = $publish ? $this->t('Publish', [], ['context' => 'GHO publication']) : $this->t('Unpublish', [], ['context' => 'GHO publication']);
    if ($this->isAjax()) {
      $form['actions']['submit']['#ajax'] = ['callback' => '::ajaxSubmit'];
    }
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
    if ($snapshot['homepage'] !== $this->getHomepageSnapshot($homepage, $block)) {
      $form_state->setErrorByName('', $this->t('The homepage settings have changed. Reload this page before continuing.'));
    }
    $change_homepage = (bool) $form_state->getValue('change_homepage_status');
    if ($change_homepage && (!$homepage || $homepage->isPublished() === $this->publish || !$homepage->access('update') || !$homepage->get('status')->access('edit'))) {
      $form_state->setErrorByName('change_homepage_status', $this->t('You cannot change this homepage container’s publication status.'));
    }
    $make_default = (bool) $form_state->getValue('make_default');
    $replacement = $form_state->getValue('replacement_year');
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
