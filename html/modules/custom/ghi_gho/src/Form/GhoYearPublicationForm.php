<?php

namespace Drupal\ghi_gho\Form;

use Drupal\Core\Ajax\AjaxFormHelperTrait;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseModalDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\ghi_gho\Entity\GhoYear;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Changes a publication decision through a CSRF-protected confirmation.
 */
class GhoYearPublicationForm extends ConfirmFormBase {

  use AjaxFormHelperTrait;

  /**
   * Constructs the publication confirmation form.
   */
  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('entity_type.manager'));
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
    return Url::fromRoute('entity.gho_year.canonical', ['gho_year' => $this->year->id()]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?GhoYear $gho_year = NULL, bool $publish = TRUE) {
    $this->year = $gho_year;
    $this->publish = $publish;
    if (!$form_state->has('revision_id')) {
      $form_state->set('revision_id', $gho_year->getRevisionId());
    }
    $form = parent::buildForm($form, $form_state);
    $form['revision_log'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Reason for this change'),
      '#required' => TRUE,
      '#rows' => 3,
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
    $entity = $this->entityTypeManager->getStorage('gho_year')->loadUnchanged($this->year->id());
    if (!$entity || $entity->getRevisionId() != $form_state->get('revision_id')) {
      $form_state->setErrorByName('', $this->t('The publication decision has changed. Reload this page before continuing.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->publish ? $this->year->setPublished() : $this->year->setUnpublished();
    $this->year->setRevisionLogMessage($form_state->getValue('revision_log'));
    $this->year->save();
    $this->messenger()->addStatus($this->t('Updated publication status for GHO @year.', ['@year' => $this->year->label()]));
    $form_state->setRedirectUrl($this->getCancelUrl());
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
