<?php

namespace Drupal\ghi_content\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_blocks\Interfaces\MultiStepFormBlockInterface;
use Drupal\ghi_blocks\Interfaces\OverrideDefaultTitleBlockInterface;
use Drupal\ghi_content\Entity\Document as DocumentNode;
use Drupal\ghi_content\RemoteContent\RemoteChapterInterface;
use Drupal\ghi_content\RemoteContent\RemoteContentInterface;
use Drupal\ghi_content\RemoteContent\RemoteContentItemBaseInterface;
use Drupal\ghi_content\RemoteContent\RemoteDocumentInterface;
use Drupal\ghi_form_elements\Helpers\FormElementHelper;
use Drupal\hpc_common\Plugin\HPCBlockMetadata;

/**
 * Provides a 'DocumentChapter' block.
 */
#[Block(
  id: 'document_chapter',
  admin_label: new TranslatableMarkup('Document chapter'),
  category: new TranslatableMarkup('Narrative Content'),
  context_definitions: [
    'node' => new EntityContextDefinition('entity:node', new TranslatableMarkup('Node'), required: FALSE),
  ]
)]
class DocumentChapter extends ContentBlockBase implements MultiStepFormBlockInterface, OverrideDefaultTitleBlockInterface, RemoteContentItemBlockInterface {

  /**
   * {@inheritdoc}
   */
  public static function metadata(): ?HPCBlockMetadata {
    return new HPCBlockMetadata(
      configForms: [
        'document_select' => [
          'title' => 'Document selection',
          'callback' => 'documentSelectForm',
          'base_form' => TRUE,
        ],
        'chapter' => [
          'title' => 'Chapter',
          'callback' => 'chapterForm',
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
  public function getConfiguration() {
    // Work around an issue with updating "Show title". The logic for title
    // display in GHIBlockBase is confusing, but setting the configured label
    // to NULL here works for the moment.
    $configuration = parent::getConfiguration();
    $configuration['label'] = NULL;
    return $configuration;
  }

  /**
   * {@inheritdoc}
   */
  public function buildContent() {
    $chapter = $this->getChapter();
    if (!$chapter) {
      return NULL;
    }
    $document_node = $this->documentManager->loadNodeForRemoteContent(
      $this->getDocument()
    );
    if (!$document_node instanceof DocumentNode) {
      return NULL;
    }
    $cacheability = $this->documentArticleContext->createCacheability($document_node);
    $articles = $this->documentArticleContext->prepareArticles(
      $this->documentArticleContext->loadArticlesForChapter($chapter, TRUE),
      $document_node,
      $cacheability
    );

    if (empty($articles)) {
      return NULL;
    }

    // Prepare the build.
    $build = [
      '#cache' => [
        'tags' => $cacheability->getCacheTags(),
        'contexts' => ['url.path'],
        'max-age' => $cacheability->getCacheMaxAge(),
      ],
      '#attributes' => [
        'class' => [],
      ],
    ];

    $tabs = [
      [
        'title' => [
          '#markup' => Markup::create('<a name="@chapter_id">@title</a>', [
            '@chapter_id' => $chapter->getId(),
            '@title' => $chapter->getTitle(),
          ]),
        ],
        'items' => [
          'summary' => [
            '#type' => 'html_tag',
            '#tag' => 'div',
            '#attributes' => [
              'class' => ['chapter-summary'],
            ],
            'summary' => [
              '#markup' => $chapter->getSummary(),
            ],
          ],
          'article_collection' => [
            '#theme' => 'article_collection_cards',
            '#title' => $this->t('Article collection'),
            '#articles' => $articles,
            '#options' => [
              'columns' => 3,
            ],
          ],
        ],
      ],
    ];

    if ($tabs) {
      $build[] = [
        '#theme' => 'tab_container',
        '#tabs' => $tabs,
      ];
    }
    if ($document_node->isProtected()) {
      $build['#attributes']['class'][] = 'protected';
      if (!$document_node->protectedAccess()) {
        $build['#attributes']['class'][] = 'protected-no-access';
      }
    }
    return $build;
  }

  /**
   * Returns generic default configuration for block plugins.
   *
   * @return array
   *   An associative array with the default configuration.
   */
  protected function getConfigurationDefaults() {
    return [
      'document_select' => [
        'document' => [
          'remote_source' => NULL,
          'document_id' => NULL,
        ],
      ],
      'chapter' => [
        'chapter_id' => NULL,
      ],
      'display' => [
        'label' => NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function label() {
    // Overriding this should not be necessary, but there seems to be an issue
    // with GHIBlockBase's handling of OverrideDefaultTitleBlockInterface.
    return $this->getBlockConfig()['display']['label'] ?: parent::label();
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultTitle() {
    if (!$chapter = $this->getChapter()) {
      return NULL;
    }
    $document = $this->getDocument();
    return new TranslatableMarkup('<a name="@chapter_id" class="anchor"></a>@title', [
      '@chapter_id' => 'chapter-' . $document->getChapterNumber($chapter->getId()),
      '@title' => $chapter->getTitle(),
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultSubform($is_new = FALSE) {
    if (!$this->getDocument()) {
      return 'document_select';
    }
    return 'chapter';
  }

  /**
   * {@inheritdoc}
   */
  public function getTitleSubform() {
    return 'display';
  }

  /**
   * {@inheritdoc}
   */
  public function canShowSubform(array $form, FormStateInterface $form_state, $subform_key) {
    if ($subform_key == 'chapter') {
      return $this->getDocument() instanceof RemoteDocumentInterface;
    }
    return !$this->lockDocument();
  }

  /**
   * Select document form.
   */
  public function documentSelectForm(array $form, FormStateInterface $form_state) {
    $form['document'] = [
      '#type' => 'remote_document',
      '#default_value' => $this->getDocument(),
      '#required' => TRUE,
      '#ghi_tagify_replacement' => ['confirm' => 'select'],
      '#ghi_remote_selection_reset' => ['chapter', 'chapter_id'],
      '#element_validate' => [[ContentBlockBase::class, 'validateRemoteSelection']],
    ];

    $form['select_document'] = [
      '#type' => 'submit',
      '#value' => $this->t('Select this document'),
      '#element_submit' => [get_class($this) . '::ajaxMultiStepSubmit'],
      '#ajax' => [
        'callback' => [$this, 'navigateFormStep'],
        'wrapper' => $this->getContainerWrapper(),
        'effect' => 'fade',
        'method' => 'replace',
        'parents' => ['settings', 'container'],
      ],
      '#next_step' => 'chapter',
      '#attributes' => [
        'data-ghi-tagify-confirm' => FormElementHelper::getStateSelector($form, ['document', 'document_id']),
      ],
    ];

    return $form;
  }

  /**
   * Chapter config form.
   */
  public function chapterForm(array $form, FormStateInterface $form_state) {
    $document = $this->getDocument();
    $chapter = $this->getChapter();
    $form['document_summary'] = [
      '#type' => 'item',
      '#title' => $this->lockDocument() ? $this->t('Document (locked)') : $this->t('Selected document'),
      '#markup' => $document->getSource()->getPluginLabel() . ': ' . $document->getTitle(),
      '#weight' => -2,
    ];

    $form['label']['#weight'] = -1;
    $form['label']['#default_value'] = NULL;

    $options = array_map(function (RemoteChapterInterface $chapter) {
      $title = $chapter->getTitle();
      if ($chapter->isHidden()) {
        $title .= ' (hidden from navigation)';
      }
      return $title;
    }, $document->getChapters());

    $form['chapter_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Chapter'),
      '#description' => $this->t('Select a chapter from the document.'),
      '#options' => $options,
      '#limit' => 1,
      '#cols' => 3,
      '#default_value' => $chapter ? $chapter->getId() : NULL,
    ];
    return $form;
  }

  /**
   * Display form.
   */
  public function displayForm(array $form, FormStateInterface $form_state) {
    return $form;
  }

  /**
   * Get the configured document.
   *
   * @return \Drupal\ghi_content\RemoteContent\RemoteDocumentInterface
   *   The remote document.
   */
  public function getDocument() {
    $conf = $this->getBlockConfig();
    $remote_source_key = $conf['document_select']['document']['remote_source'] ?? NULL;
    if (!$remote_source_key) {
      return NULL;
    }
    /** @var \Drupal\ghi_content\RemoteSource\RemoteSourceManager $remote_source_manager */
    $remote_source_manager = \Drupal::service('plugin.manager.remote_source');
    $remote_source = $remote_source_manager->createInstance($remote_source_key);
    $document_id = $conf['document_select']['document']['document_id'] ?? NULL;
    if (!$remote_source || !$document_id) {
      return NULL;
    }
    return $remote_source->getDocument($document_id);
  }

  /**
   * {@inheritdoc}
   */
  public function referencesRemoteContent(RemoteContentInterface $content): bool {
    $reference = $this->getBlockConfig()['document_select']['document'] ?? [];
    return $content instanceof RemoteDocumentInterface
      && ($reference['remote_source'] ?? NULL) == $content->getSource()->getPluginId()
      && ($reference['document_id'] ?? NULL) == $content->getId();
  }

  /**
   * {@inheritdoc}
   */
  public function getRemoteContentItem(RemoteContentInterface $content): ?RemoteContentItemBaseInterface {
    if (!$content instanceof RemoteDocumentInterface || !$this->referencesRemoteContent($content)) {
      return NULL;
    }
    $chapter_id = $this->getBlockConfig()['chapter']['chapter_id'] ?? NULL;
    return $chapter_id ? $content->getChapter($chapter_id) : NULL;
  }

  /**
   * Get the configured paragraph from the document.
   *
   * @return \Drupal\ghi_content\RemoteContent\RemoteChapterInterface|null
   *   A chapter object as retrieved from the document.
   */
  public function getChapter() {
    $document = $this->getDocument();
    $conf = $this->getBlockConfig();
    if (!$document || empty($conf['chapter']['chapter_id'])) {
      return NULL;
    }
    $chapter_id = $conf['chapter']['chapter_id'];
    return $document->getChapter($chapter_id);
  }

  /**
   * Check if the document is locked for this chapter element.
   *
   * The document for a chapter is locked if there is a document set and if
   * additionally the lock_document flag is set in the configuration.
   *
   * @return bool
   *   TRUE if the document is locked, FALSE otherwise.
   */
  public function lockDocument() {
    return $this->getDocument() && !empty($this->configuration['lock_document']);
  }

}
