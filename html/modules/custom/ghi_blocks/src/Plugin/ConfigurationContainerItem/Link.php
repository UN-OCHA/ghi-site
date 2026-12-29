<?php

namespace Drupal\ghi_blocks\Plugin\ConfigurationContainerItem;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\RenderElementBase;
use Drupal\Core\Render\Element\VerticalTabs;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\file\FileInterface;
use Drupal\ghi_blocks\Traits\LinkImageTrait;
use Drupal\ghi_blocks\Traits\VerticalTabsTrait;
use Drupal\ghi_form_elements\Attribute\ConfigurationContainerItem;
use Drupal\ghi_form_elements\ConfigurationContainerItemPluginBase;
use Drupal\ghi_form_elements\Helpers\FormElementHelper;
use Drupal\ghi_form_elements\Traits\CustomLinkTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a link item for configuration containers.
 */
#[ConfigurationContainerItem(
  id: 'link',
  label: new TranslatableMarkup('Link'),
  description: new TranslatableMarkup('This item displays a link with a title, a description and an optional image.'),
)]
class Link extends ConfigurationContainerItemPluginBase {

  use CustomLinkTrait;
  use LinkImageTrait;
  use VerticalTabsTrait;

  const TITLE_MAX_LENGTH = 150;
  const DESCRIPTION_MAX_LENGTH = 250;
  const THUMBNAIL_DIRECTORY = 'public://content-panes/link-images/';

  /**
   * The date formatter service.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  public $dateFormatter;

  /**
   * The embargoed access manager service.
   *
   * @var \Drupal\ghi_embargoed_access\EmbargoedAccessManager
   */
  protected $embargoedAccessManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): Link {
    /** @var self $instance */
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->dateFormatter = $container->get('date.formatter');
    $instance->cropManager = $container->get('ghi_image.crop_manager');
    $instance->embargoedAccessManager = $container->has('ghi_embargoed_access.manager') ? $container->get('ghi_embargoed_access.manager') : NULL;
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm($element, FormStateInterface $form_state) {
    $element['#attached']['library'] = [
      'ghi_blocks/block_config.links',
      'maxlength/maxlength',
    ];

    $element = parent::buildForm($element, $form_state);

    $element['tabs'] = [
      '#type' => 'vertical_tabs',
      '#parents' => array_merge($element['#parents'], ['tabs']),
      '#default_tab' => 'link',
    ];

    $element['label'] = [
      '#title' => $this->t('Title'),
      '#required' => TRUE,
      '#maxlength' => self::TITLE_MAX_LENGTH,
      '#attributes' => [
        'data-maxlength' => self::TITLE_MAX_LENGTH,
        '#maxlength_js_enforce' => TRUE,
        'class' => ['maxlength'],
      ],
    ] + $element['label'];

    $element['link'] = [
      '#type' => 'details',
      '#title' => $this->t('Link'),
      '#tree' => TRUE,
      '#group' => 'tabs',
    ];

    $element['link']['link'] = [
      '#type' => 'custom_link',
      '#title' => $this->t('Add a link to this element'),
      '#default_value' => $this->config['link']['link'] ?? [],
      '#element_context' => $this->getContext(),
      '#no_label' => TRUE,
      '#required' => TRUE,
    ];

    $element['content'] = [
      '#type' => 'details',
      '#title' => $this->t('Content and description'),
      '#tree' => TRUE,
      '#group' => 'tabs',
    ];
    $element['content']['date'] = [
      '#type' => 'date',
      '#title' => $this->t('Date'),
      '#default_value' => $this->config['content']['date'] ?? date('Y-m-d'),
      '#required' => TRUE,
    ];

    $element['content']['description_toggle'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use free-text description instead of the date.'),
      '#default_value' => $this->config['content']['description_toggle'] ?? NULL,
    ];
    $toggle_selector = FormElementHelper::getStateSelector($element, ['content', 'description_toggle']);
    $element['content']['description'] = [
      '#type' => 'text_format',
      '#title' => $this->t('Description'),
      '#format' => 'wysiwyg_simple',
      '#allowed_formats' => ['wysiwyg_simple'],
      '#default_value' => $this->config['content']['description']['value'] ?? NULL,
      '#states' => [
        'visible' => [
          ':input[name="' . $toggle_selector . '"]' => ['checked' => TRUE],
        ],
      ],
      '#attributes' => [
        'data-maxlength' => self::DESCRIPTION_MAX_LENGTH,
        '#maxlength_js_enforce' => TRUE,
        'class' => ['maxlength'],
      ],
    ];

    $element['image'] = [
      '#type' => 'details',
      '#title' => $this->t('Image'),
      '#tree' => TRUE,
      '#group' => 'tabs',
    ];
    $element['image']['image'] = $this->buildImageUpload(self::THUMBNAIL_DIRECTORY, $this->config['image']['image'] ?? []);
    $element['image']['image']['#field_name'] = $this->t('Image');
    // Existing links can still have a paper_size crop, but the selector was
    // disabled in HPC-9391. New submissions use the 16:9 crop.
    $element['image']['crop_type'] = [
      '#type' => 'value',
      '#value' => self::CROP_TYPES[0],
    ];

    $element['#element_validate'] = [
      [static::class, 'validateElement'],
    ];

    // Let the tab element set itself up.
    VerticalTabs::processVerticalTabs($element['tabs'], $form_state, $form_state->getCompleteForm());
    RenderElementBase::processGroup($element['tabs']['group'], $form_state, $form_state->getCompleteForm());

    $this->processVerticalTabs($element, $form_state);

    return $element;
  }

  /**
   * Validate the link form element.
   *
   * @param array $element
   *   The element build in ::buildForm().
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state object.
   * @param array $complete_form
   *   The complete form that contains the element.
   */
  public static function validateElement(&$element, FormStateInterface $form_state, &$complete_form) {
    // @todo This repeats logic from
    // \Drupal\ghi_form_elements\Element\CustomLink::elementValidate().
    $link_config = NestedArray::getValue($form_state->getValue($element['#parents']), ['link', 'link']) ?? [];
    if ($link_config['link_type'] == 'custom') {
      $url = NestedArray::getValue($link_config, ['link_custom', 'url']);
      $transformed_url = self::transformUrl($url);
      if (!$transformed_url) {
        $form_state->setError($element['link']['link']['link_custom']['url'], t('The link URL must be valid and accessible.'));
      }
      if (!$form_state->hasAnyErrors() && $transformed_url !== $url) {
        $form_state->setValue(array_merge($element['#parents'], ['link', 'link', 'link_custom', 'url']), $transformed_url);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array $values, $mode) {
    $this->submitImageCrop($values['image'] ?? [], $mode);
  }

  /**
   * {@inheritdoc}
   */
  public function getRenderArray() {
    $link_config = NestedArray::getValue($this->config, ['link', 'link']) ?? [];
    $link = $this->getLinkFromConfiguration($link_config, $this->getContext());
    if (!$link) {
      return [];
    }
    return [
      '#theme' => 'link_box',
      '#title' => $this->getLabel() ?? '',
      '#description' => $this->getDescription(),
      '#link' => $link->toRenderable(),
      '#image_fid' => $this->getImageFileId(),
      '#image_style' => ($this->config['image']['crop_type'] ?? NULL) === 'paper_size' ? 'paper_size' : self::RESPONSIVE_IMAGE_STYLE,
    ];
  }

  /**
   * Get the URL preview string for the link.
   *
   * @return string
   *   The string representation of the url.
   */
  public function getUrlString() {
    $link = $this->getLinkFromConfiguration($this->config['link']['link'], $this->getContext());
    $url = $link?->getUrl() ?? NULL;
    $url_string = $url?->toString();
    $classes = [];
    if ($url && $this->embargoedAccessManager && $this->embargoedAccessManager->isProtectedUrl($url)) {
      $classes[] = 'protected';
    }
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $url_string,
      '#attributes' => ['class' => $classes],
    ];
  }

  /**
   * Get the date for a link.
   *
   * @return string|null
   *   The formatted date of the link.
   */
  public function getFormattedDate() {
    $date = $this->config['content']['date'];
    $timestamp = strtotime($date);
    return $timestamp ? $this->dateFormatter->format($timestamp, 'custom', 'd M Y') : NULL;
  }

  /**
   * Get the image file if any has been uploaded.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file entity object or NULL.
   */
  public function getImageFile(): ?FileInterface {
    $file_id = $this->getImageFileId();
    return $file_id ? $this->entityTypeManager->getStorage('file')->load($file_id) : NULL;
  }

  /**
   * Get the image preview.
   *
   * @return array
   *   A render array.
   */
  public function getImage(): ?array {
    $file = $this->getImageFile();
    if (!$file) {
      return NULL;
    }
    $image_style = self::PREVIEW_IMAGE_STYLE;
    if (($this->config['image']['crop_type'] ?? NULL) === 'paper_size') {
      $image_style = 'paper_size_480';
    }
    return [
      '#theme' => 'image_style',
      '#style_name' => $image_style,
      '#uri' => $file->getFileUri(),
      '#attached' => [
        'library' => [
          'ghi_blocks/block_config.links',
        ],
      ],
    ];
  }

  /**
   * Builds the description or date shared by the preview and public layouts.
   */
  public function getDescription(): array {
    if (!$this->shouldDisplayDescription()) {
      return ['#plain_text' => $this->getFormattedDate() ?? ''];
    }
    return [
      '#type' => 'processed_text',
      '#text' => $this->config['content']['description']['value'] ?? '',
      '#format' => 'wysiwyg_simple',
    ];
  }

  /**
   * Whether the link should display the description or not.
   *
   * @return bool
   *   TRUE if the description should be shown, FALSE otherwise which will show
   *   the date.
   */
  protected function shouldDisplayDescription() {
    return !empty($this->config['content']['description_toggle']);
  }

  /**
   * Get the file id of the uploaded image if any.
   *
   * @return int|null
   *   The file id or NULL.
   */
  private function getImageFileId() {
    if (empty($this->config['image']['image']) || !is_array($this->config['image']['image'])) {
      return NULL;
    }
    return reset($this->config['image']['image']);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigurationErrors() {
    $errors = [];
    if (!$this->getRenderArray()) {
      $errors[] = $this->t('The link cannot be rendered. Verify that the target page is publicly available.');
    }
    return $errors;
  }

}
