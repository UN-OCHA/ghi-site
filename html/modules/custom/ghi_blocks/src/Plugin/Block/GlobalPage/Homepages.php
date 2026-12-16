<?php

namespace Drupal\ghi_blocks\Plugin\Block\GlobalPage;

use Drupal\Component\Plugin\Exception\ContextException;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Render\Markup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_blocks\Interfaces\OverrideDefaultTitleBlockInterface;
use Drupal\ghi_blocks\Plugin\Block\GHIBlockBase;
use Drupal\ghi_blocks\Traits\HomepageBlockTrait;
use Drupal\hpc_common\Plugin\HPCBlockMetadata;
use Drupal\hpc_common\Helpers\BlockHelper;
use Drupal\hpc_downloads\Interfaces\HPCDownloadContainerInterface;

/**
 * Provides a 'Homepages' block.
 */
#[Block(
  id: 'global_homepages',
  admin_label: new TranslatableMarkup('Homepages (year switchable)'),
  category: new TranslatableMarkup('Global'),
  context_definitions: [
    'node' => new EntityContextDefinition('entity:node', new TranslatableMarkup('Node'), required: FALSE),
    'year' => new ContextDefinition(data_type: 'integer', label: new TranslatableMarkup("Year"), required: FALSE),
  ]
)]
class Homepages extends GHIBlockBase implements OverrideDefaultTitleBlockInterface, HPCDownloadContainerInterface {

  use HomepageBlockTrait;

  /**
   * {@inheritdoc}
   */
  public static function metadata(): ?HPCBlockMetadata {
    return new HPCBlockMetadata(
      defaultTitle: 'Operations',
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    // Both the year options and the saved default can change independently of
    // the currently displayed container. Include them in the content cache too.
    return Cache::mergeTags(parent::getCacheTags(), ['node_list:homepage'], $this->getHomepageEntity()?->getCacheTags() ?? []);
  }

  /**
   * {@inheritdoc}
   */
  public function buildContent() {
    $homepage = $this->getHomepage();
    if (!$homepage) {
      return [];
    }
    $build = [
      '#type' => 'container',
    ];

    // Make sure that the block title doesn't display.
    // @see GhiBlockBase::build() for details.
    $build['#title_processed'] = TRUE;
    $this->configuration['label_display'] = FALSE;

    // Custom build the block title inside the block content so that it get's
    // replaced when using the year switcher.
    $build['title_wrapper'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => [
          'title-wrapper',
          'content-width',
        ],
      ],
      'title' => [
        '#markup' => Markup::create('<h2 class="cd-block-title">' . parent::label() . '</h2>'),
      ],
    ];
    // Keep the selector aligned with the displayed container, including the
    // configured default year and the fallback if that year is unavailable.
    if ($year_switcher = $this->buildHomepageYearSwitcher($homepage->getYear())) {
      $build['title_wrapper']['title'][] = $year_switcher;
    }
    $build[] = $this->entityTypeManager->getViewBuilder('node')->view($homepage, 'embed');
    return $build;
  }

  /**
   * Get the current homepage container.
   *
   * @return \Drupal\ghi_homepage\Entity\Homepage|null
   *   The homepage container node.
   */
  private function getHomepage() {
    $homepages = $this->getHomepages();
    $year = $this->getHomepageYear();
    return $homepages[$year] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function findContainedPlugin($plugin_id, $block_uuid) {
    $homepages = $this->getHomepages();
    foreach ($homepages as $homepage) {
      if ($block = BlockHelper::getBlockInstanceFromEntity($homepage, $plugin_id, $block_uuid)) {
        /** @var \Drupal\ghi_blocks\Plugin\Block\GHIBlockBase $block */
        if ($block->hasContext('year')) {
          try {
            $block->setContextValue('year', $homepage->getYear());
          }
          catch (ContextException $e) {
            // Just catch this silently and see later where the issue is.
          }
        }
        return $block;
      }
    }
    return NULL;
  }

  /**
   * Get the currently configured year for this homepage block.
   *
   * @return int
   *   The configured year.
   */
  public function getHomepageYear() {
    $available_years = $this->getAvailableYears();
    $requested_year = $this->getPageArgument('year') ?? $this->getBlockConfig()['year'];
    if ($requested_year && in_array($requested_year, $available_years)) {
      return $requested_year;
    }
    return reset($available_years);
  }

  /**
   * Returns generic default configuration for block plugins.
   *
   * @return array
   *   An associative array with the default configuration.
   */
  protected function getConfigurationDefaults() {
    return [
      'year' => date('Y'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigForm(array $form, FormStateInterface $form_state) {
    $form['year'] = [
      '#type' => 'select',
      '#title' => $this->t('Default year'),
      '#description' => $this->t('Select the year that will show initially when a user first visits the homepage.'),
      '#options' => $this->getHomepageSwitcherOptions(),
      '#default_value' => $this->getDefaultFormValueFromFormState($form_state, 'year'),
    ];
    return $form;
  }

}
