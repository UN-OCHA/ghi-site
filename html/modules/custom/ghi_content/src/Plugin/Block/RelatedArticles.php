<?php

namespace Drupal\ghi_content\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_blocks\Interfaces\MultiStepFormBlockInterface;
use Drupal\ghi_blocks\Interfaces\OptionalTitleBlockInterface;
use Drupal\ghi_blocks\Traits\ListDisplayTrait;
use Drupal\ghi_content\Entity\Article;
use Drupal\ghi_sections\Entity\SectionNodeInterface;
use Drupal\hpc_common\Plugin\HPCBlockMetadata;
use Drupal\hpc_common\Traits\EntityHelperTrait;

/**
 * Provides an 'RelatedArticles' block.
 */
#[Block(
  id: 'related_articles',
  admin_label: new TranslatableMarkup('Related articles'),
  category: new TranslatableMarkup('Narrative Content'),
  context_definitions: [
    'node' => new EntityContextDefinition('entity:node', new TranslatableMarkup('Node')),
  ],
)]
class RelatedArticles extends ContentBlockBase implements MultiStepFormBlockInterface, OptionalTitleBlockInterface {

  use ListDisplayTrait;
  use EntityHelperTrait;

  /**
   * {@inheritdoc}
   */
  public static function metadata(): ?HPCBlockMetadata {
    return new HPCBlockMetadata(
      configForms: [
        'articles' => [
          'title' => 'Articles',
          'callback' => 'articlesForm',
          'base_form' => TRUE,
        ],
        'display' => [
          'title' => 'Display',
          'callback' => 'displayForm',
        ],
      ]
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildContent() {
    if ($this->isIndexingRequest()) {
      return;
    }

    // The block caches entities before theme preprocessing. Include hidden
    // articles so publishing one invalidates the cached selection.
    $cache = new CacheableMetadata();
    $articles = $this->getArticles();
    foreach ($articles as $id => $article) {
      $access = $article->access('view', NULL, TRUE);
      $cache->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        $cache->addCacheTags($article->getCacheTagsToInvalidate());
        unset($articles[$id]);
        continue;
      }
      $cache->addCacheableDependency($article);
    }

    $build = [];
    $cache->applyTo($build);
    if (empty($articles)) {
      return $build;
    }

    return $this->applyListDisplay($build + [
      '#theme' => 'related_articles_cards',
      '#title' => $this->label(),
      '#articles' => $articles,
    ], $this->getBlockConfig()['display'] ?? []);
  }

  /**
   * Excludes related content from CLI and batch indexing.
   */
  protected function isIndexingRequest(): bool {
    return PHP_SAPI === 'cli' || str_starts_with($this->getCurrentUri(), '/batch');
  }

  /**
   * Returns generic default configuration for block plugins.
   *
   * @return array
   *   An associative array with the default configuration.
   */
  protected function getConfigurationDefaults() {
    return [
      'articles' => [
        'article_select' => [
          'entity_ids' => [],
        ],
      ],
      'display' => [],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultSubform($is_new = FALSE) {
    return 'articles';
  }

  /**
   * {@inheritdoc}
   */
  public function getTitleSubform() {
    return 'display';
  }

  /**
   * Form callback for the articles configuration form.
   */
  public function articlesForm(array $form, FormStateInterface $form_state) {
    $entity_ids = $this->getDefaultFormValueFromFormState($form_state, ['article_select', 'entity_ids']) ?? [];
    $form['article_select'] = [
      '#type' => 'article_select',
      '#default_value' => $entity_ids,
    ];
    return $form;
  }

  /**
   * Form callback for the display configuration form.
   */
  public function displayForm(array $form, FormStateInterface $form_state) {
    return $this->addCompactListSettings($form, $form_state);
  }

  /**
   * Get the configured articles in section context before checking access.
   *
   * @return \Drupal\ghi_content\Entity\Article[]
   *   An array of entity objects indexed by their ids.
   */
  protected function getArticles(): array {
    $conf = $this->getBlockConfig();
    $entity_keys = $conf['articles']['article_select']['entity_ids'] ?? [];
    $node = $this->getPageNode();
    $section = $this->getCurrentBaseEntity();
    $articles = [];
    foreach (self::loadEntitiesByCompositeIds($entity_keys) as $article) {
      if (!$article instanceof Article || $article->id() == $node?->id()) {
        continue;
      }
      if ($section instanceof SectionNodeInterface && $article->isPartOfSection($section)) {
        $article->setContextNode($section);
      }
      $articles[$article->id()] = $article;
    }
    return $articles;
  }

}
