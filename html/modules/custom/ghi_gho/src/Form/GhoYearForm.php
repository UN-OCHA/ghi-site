<?php

namespace Drupal\ghi_gho\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_gho\GhoYearRange;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates a year without publishing it.
 */
class GhoYearForm extends ContentEntityForm {

  /**
   * The supported administrative year range.
   */
  protected GhoYearRange $yearRange;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->yearRange = $container->get('ghi_gho.year_range');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);
    $years = $this->entityTypeManager->getStorage('gho_year')->loadByProperties();
    $minimum = $this->yearRange->getMinimumYear();
    $next = max($minimum, $years ? max(array_keys($years)) + 1 : (int) date('Y'));
    // Core intentionally denies widget editing of integer entity IDs. Accept
    // the initial year separately; existing years have no edit form.
    $form['year_input'] = [
      '#type' => 'number',
      '#title' => $this->t('Year'),
      '#min' => $minimum,
      '#max' => 9999,
      '#step' => 1,
      '#required' => TRUE,
      '#default_value' => $next <= 9999 ? $next : NULL,
      '#weight' => -10,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function buildEntity(array $form, FormStateInterface $form_state) {
    $entity = parent::buildEntity($form, $form_state);
    $entity->set('year', $form_state->getValue('year_input'));
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $entity = parent::validateForm($form, $form_state);
    if ($entity->id() !== NULL && $this->entityTypeManager->getStorage('gho_year')->load($entity->id())) {
      $form_state->setErrorByName('year_input', $this->t('This GHO year already exists.'));
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $this->entity->setUnpublished();
    if (!$this->entity->getRevisionLogMessage()) {
      $this->entity->setRevisionLogMessage((string) $this->t('Created as Draft.'));
    }
    $result = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Created GHO @year as Draft.', ['@year' => $this->entity->label()]));
    $form_state->setRedirect('entity.gho_year.canonical', ['gho_year' => $this->entity->id()]);
    return $result;
  }

}
