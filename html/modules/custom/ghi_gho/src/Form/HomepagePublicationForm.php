<?php

namespace Drupal\ghi_gho\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Ajax\AjaxFormHelperTrait;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_gho\FrontpageStateBuilder;
use Drupal\ghi_gho\HomepagePublication;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Changes only the homepage container's status without leaving the GHO page.
 */
class HomepagePublicationForm extends FormBase {

  use AjaxFormHelperTrait;

  /**
   * The GHO year whose homepage container is being changed.
   */
  protected GhoYear $year;

  /**
   * Constructs the inline publication form.
   *
   * Protected properties let FormBase serialize service IDs for AJAX rebuilds.
   */
  public function __construct(protected HomepagePublication $homepagePublication, protected FrontpageStateBuilder $stateBuilder, protected CsrfTokenGenerator $csrfToken, protected TimeInterface $requestTimeService) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('ghi_gho.homepage_publication'), $container->get('ghi_gho.frontpage_state_builder'), $container->get('csrf_token'), $container->get('datetime.time'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ghi_gho_homepage_publication_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?GhoYear $gho_year = NULL) {
    $this->year = $gho_year;
    $homepage = $this->homepagePublication->getHomepages()[(int) $gho_year->id()] ?? NULL;
    $form['#access'] = $this->currentUser()->hasPermission('manage gho publication') && $homepage?->access('update') && $homepage->get('status')->access('edit');
    if (!$form['#access']) {
      return $form;
    }
    // Keep the AJAX validation target stable across rebuilt forms.
    $form['#id'] = 'ghi-gho-homepage-publication-form';
    $form['#attributes']['data-drupal-selector'] = $form['#id'];
    $form['#attached']['library'][] = 'ghi_gho/admin';
    $form['#cache']['max-age'] = 0;
    // Include status as well as revision: callers can save a publication
    // change without creating a revision. Stale clicks must not reverse it.
    $snapshot = $homepage->id() . ':' . $homepage->getRevisionId() . ':' . (int) $homepage->isPublished();
    $form['homepage_revision'] = ['#type' => 'hidden', '#default_value' => $snapshot];
    $form['homepage_revision_token'] = ['#type' => 'hidden', '#default_value' => $this->csrfToken->get($snapshot)];
    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $homepage->isPublished() ? $this->t('Unpublish homepage container') : $this->t('Publish homepage container'),
      '#ajax' => ['callback' => '::ajaxSubmit'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $homepage = $this->homepagePublication->getHomepages()[(int) $this->year->id()] ?? NULL;
    if (!$this->currentUser()->hasPermission('manage gho publication') || !$homepage?->access('update') || !$homepage->get('status')->access('edit')) {
      $form_state->setErrorByName('', $this->t('You cannot change this homepage container’s publication status.'));
      return;
    }
    $snapshot = (string) $form_state->getValue('homepage_revision');
    $current = $homepage->id() . ':' . $homepage->getRevisionId() . ':' . (int) $homepage->isPublished();
    if (!$this->csrfToken->validate((string) $form_state->getValue('homepage_revision_token'), $snapshot) || $snapshot !== $current) {
      $form_state->setErrorByName('', $this->t('The homepage settings have changed. Reload this page before continuing.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $homepage = $this->homepagePublication->getHomepages()[(int) $this->year->id()];
    $publish = !$homepage->isPublished();
    $publish ? $homepage->setPublished() : $homepage->setUnpublished();
    $homepage->setNewRevision(TRUE);
    $homepage->setRevisionUserId($this->currentUser()->id());
    $homepage->setRevisionCreationTime($this->requestTimeService->getRequestTime());
    $homepage->setRevisionLogMessage($publish ? $this->t('Published homepage container from GHO year administration.') : $this->t('Unpublished homepage container from GHO year administration.'));
    $homepage->save();
    $this->messenger()->addStatus($publish ? $this->t('Published the @year homepage container.', ['@year' => $this->year->label()]) : $this->t('Unpublished the @year homepage container.', ['@year' => $this->year->label()]));
    if ($this->getRequest()->isXmlHttpRequest()) {
      // The next action needs fresh revision tokens rather than the hidden
      // values submitted for the completed action.
      $input = $form_state->getUserInput();
      unset($input['homepage_revision'], $input['homepage_revision_token']);
      $form_state->setUserInput($input);
      $form_state->unsetValue('homepage_revision');
      $form_state->unsetValue('homepage_revision_token');
      $form_state->setRebuild(TRUE);
    }
    $form_state->setRedirect('entity.gho_year.canonical', ['gho_year' => $this->year->id()], ['query' => ['view' => 'frontpage']]);
  }

  /**
   * {@inheritdoc}
   */
  protected function successfulAjaxSubmit(array $form, FormStateInterface $form_state) {
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#ghi-gho-frontpage-state', $this->stateBuilder->build($this->year, $form)));
    return $response;
  }

}
