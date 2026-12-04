<?php

namespace Drupal\ghi_form_elements_test\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Exercises the shared Tagify integration with its supported transports.
 */
class TagifyTestForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ghi_form_elements_tagify_test';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $settings = ['target_bundles' => ['tags']];
    $form['tags'] = [
      '#type' => 'entity_autocomplete_tagify',
      '#title' => $this->t('Tags'),
      '#target_type' => 'taxonomy_term',
      '#selection_settings' => $settings,
      '#autocreate' => TRUE,
      '#cardinality' => -1,
    ];
    $form['after_tags'] = ['#type' => 'textfield', '#title' => $this->t('After tags')];
    $form['lookup'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Existing reference'),
      '#target_type' => 'taxonomy_term',
      '#selection_settings' => $settings,
    ];
    $form['article'] = [
      '#type' => 'remote_article_autocomplete',
      '#title' => $this->t('Article'),
      '#remote_source' => 'hpc_content_module_test',
    ];
    $form['after'] = ['#type' => 'textfield', '#title' => $this->t('Outside')];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

}
