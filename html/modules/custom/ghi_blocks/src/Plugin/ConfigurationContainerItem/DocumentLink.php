<?php

namespace Drupal\ghi_blocks\Plugin\ConfigurationContainerItem;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_blocks\Element\DocumentLink as DocumentLinkElement;
use Drupal\ghi_blocks\Traits\LinkImageTrait;
use Drupal\ghi_blocks\Traits\VerticalTabsTrait;
use Drupal\ghi_form_elements\Attribute\ConfigurationContainerItem;
use Drupal\ghi_form_elements\ConfigurationContainerItemPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a document link item for configuration containers.
 */
#[ConfigurationContainerItem(
  id: 'document_link',
  label: new TranslatableMarkup('Document link'),
  description: new TranslatableMarkup('This item displays a document link, supporting multiple languages.'),
)]
class DocumentLink extends ConfigurationContainerItemPluginBase {

  use LinkImageTrait;
  use VerticalTabsTrait;

  const TITLE_MAX_LENGTH = 50;

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  public $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): DocumentLink {
    /** @var self $instance */
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->dateFormatter = $container->get('date.formatter');
    $instance->cropManager = $container->get('ghi_image.crop_manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm($element, FormStateInterface $form_state) {
    $element = parent::buildForm($element, $form_state);
    $element['label'] = [
      '#title' => $this->t('Title'),
      '#description' => $this->t('The original layout truncates titles longer than @max_length characters. Compact lists show the full title.', [
        '@max_length' => self::TITLE_MAX_LENGTH,
      ]),
    ] + $element['label'];

    $element['document_tabs'] = [
      '#type' => 'vertical_tabs',
    ];
    $element['document'] = [
      '#type' => 'details',
      '#title' => $this->t('Document'),
      '#group' => 'document_tabs',
      '#open' => TRUE,
    ];
    // Keep the tab names out of the stored item and the crop submission path.
    $element['document']['value'] = [
      '#type' => 'document_link',
      '#parents' => array_merge($element['#parents'], ['value']),
      '#default_value' => $this->config['value'] ?? NULL,
      '#unique_filetype' => FALSE,
    ];

    $element['image'] = [
      '#type' => 'details',
      '#title' => $this->t('Image'),
      '#group' => 'document_tabs',
    ];
    $element['image']['thumbnail'] = [
      '#title' => $this->t('Thumbnail'),
      '#description' => $this->t('Optional image for compact lists. Adjust the 16:9 crop after uploading.'),
      '#parents' => array_merge($element['#parents'], ['thumbnail']),
    ] + $this->buildImageUpload('public://content-panes/document-thumbnails/', $this->config['thumbnail'] ?? []);

    $this->processVerticalTabs($element, $form_state);
    return $element;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array $values, $mode) {
    $this->submitImageCrop($values, $mode);
  }

  /**
   * {@inheritdoc}
   */
  public function getRenderArray() {
    $document = $this->config['value'];
    $document['title'] = $this->config['label'];
    $document['file_details'] = DocumentLinkElement::getActiveFileDetails($document);
    if (!$document['file_details']) {
      return [];
    }
    return [
      '#theme' => 'document_link_box',
      '#document' => $document,
      '#date' => $this->getFormattedDate(),
      '#image_fid' => $this->config['thumbnail'][0] ?? NULL,
    ];
  }

  /**
   * Shows the uploaded image in the configuration container's summary table.
   */
  public function getThumbnail(): ?array {
    $fid = $this->config['thumbnail'][0] ?? NULL;
    $file = $fid ? $this->entityTypeManager->getStorage('file')->load($fid) : NULL;
    if (!$file) {
      return NULL;
    }
    return [
      '#theme' => 'image_style',
      '#style_name' => self::PREVIEW_IMAGE_STYLE,
      '#uri' => $file->getFileUri(),
      '#alt' => '',
      '#attributes' => ['loading' => 'lazy', 'width' => 128, 'height' => 72],
      '#cache' => ['tags' => $file->getCacheTags()],
    ];
  }

  /**
   * Get the date for a document link.
   *
   * @return string|null
   *   The formatted date of the document link.
   */
  public function getFormattedDate() {
    $document = $this->config['value'];
    if (empty($document['date'])) {
      return NULL;
    }
    $timestamp = strtotime($document['date']);
    return $timestamp ? $this->dateFormatter->format($timestamp, 'custom', 'd M Y') : NULL;
  }

  /**
   * Get the configured languages for a document link.
   *
   * @return string
   *   The configured languages for a document link, separated by comma.
   */
  public function getConfiguredLanguages(): string {
    $files = DocumentLinkElement::getActiveFileDetails($this->config['value'] ?? []);
    return implode(', ', array_keys($files));
  }

}
