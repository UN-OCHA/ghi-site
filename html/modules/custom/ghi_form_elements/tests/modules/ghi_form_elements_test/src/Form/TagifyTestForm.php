<?php

namespace Drupal\ghi_form_elements_test\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Exercises the shared Tagify integration with its supported transports.
 */
class TagifyTestForm extends FormBase {

  /**
   * Constructs the test form.
   */
  public function __construct(protected RemoteSourceManager $remoteSourceManager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('plugin.manager.remote_source'));
  }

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
    $form['#prefix'] = '<div id="tagify-test-form">';
    $form['#suffix'] = '</div>';
    $form['#attached']['library'][] = 'gin_lb/gin_lb';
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
      '#description' => $this->t('Keep this reference explanation after selection.'),
    ];
    $form['article'] = [
      '#type' => 'remote_article_autocomplete',
      '#title' => $this->t('Article'),
      '#remote_source' => 'hpc_content_module_test',
      '#description' => $this->t('Type the title of an article to see suggestions.'),
    ];
    $form['document'] = [
      '#type' => 'remote_document_autocomplete',
      '#title' => $this->t('Document'),
      '#remote_source' => 'hpc_content_module_test',
      '#description' => $this->t('Type the title of a document to see suggestions.'),
    ];
    $form['locked_article'] = [
      '#type' => 'remote_article_autocomplete',
      '#title' => $this->t('Locked article'),
      '#remote_source' => 'hpc_content_module_test',
      '#description' => $this->t('Type the title of an article to see suggestions.'),
      '#default_value' => $this->remoteSourceManager->createInstance('hpc_content_module_test')->getArticle(9001),
      '#disabled' => TRUE,
      '#ghi_tagify_replacement' => TRUE,
    ];
    $form['existing_article'] = $form['locked_article'];
    $form['existing_article']['#disabled'] = FALSE;
    $form['existing_article']['#title'] = $this->t('Existing article');
    $form['existing_article']['#ghi_tagify_replacement'] = FALSE;
    $form['select_existing_article'] = [
      '#type' => 'button',
      '#value' => $this->t('Select this article'),
      '#states' => ['visible' => [':input[name="existing_article"]' => ['filled' => TRUE]]],
    ];
    $source = $this->remoteSourceManager->createInstance('hpc_content_module_test');
    foreach (['replacement_article' => 'select', 'wizard_article' => 'next'] as $name => $mode) {
      $form[$name] = $form['existing_article'];
      $form[$name]['#default_value'] = $source->getArticle($form_state->getValue($name) ?: 9001);
      $form[$name]['#ghi_tagify_replacement'] = ['confirm' => $mode];
      $form[$name . '_confirm'] = [
        '#type' => 'submit',
        '#value' => $mode === 'next' ? $this->t('Next') : $this->t('Confirm replacement article'),
        '#attributes' => ['data-ghi-tagify-confirm' => $name, 'class' => ['glb-button']],
        '#submit' => ['::rebuildForm'],
        '#ajax' => ['callback' => '::ajaxForm', 'wrapper' => 'tagify-test-form'],
      ];
    }
    $form['replacement_document'] = $form['document'];
    $form['replacement_document']['#default_value'] = $source->getDocument($form_state->getValue('replacement_document') ?: 597);
    $form['replacement_document']['#ghi_tagify_replacement'] = TRUE;
    $form['empty_replacement'] = $form['article'];
    $form['empty_replacement']['#ghi_tagify_replacement'] = TRUE;
    $form['empty_replacement']['#default_value'] = $form_state->getValue('empty_replacement') ? $source->getArticle($form_state->getValue('empty_replacement')) : NULL;
    $form['rebuild'] = [
      '#type' => 'submit',
      '#value' => $this->t('Rebuild'),
      '#submit' => ['::rebuildForm'],
      '#ajax' => ['callback' => '::ajaxForm', 'wrapper' => 'tagify-test-form'],
    ];
    $form['after'] = ['#type' => 'textfield', '#title' => $this->t('Outside')];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {}

  /**
   * Rebuilds the form with its submitted references.
   */
  public function rebuildForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
  }

  /**
   * Returns the form after an AJAX action.
   */
  public function ajaxForm(array &$form, FormStateInterface $form_state): array {
    return $form;
  }

}
