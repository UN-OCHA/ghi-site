<?php

namespace Drupal\ghi_blocks\Plugin\Block\Plan;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_blocks\Interfaces\FrontendTableBlockInterface;
use Drupal\ghi_blocks\Interfaces\OverrideDefaultTitleBlockInterface;
use Drupal\ghi_blocks\Plugin\Block\GHIBlockBase;
use Drupal\ghi_blocks\Traits\PlanFootnoteTrait;
use Drupal\ghi_blocks\Traits\TableSoftLimitTrait;
use Drupal\ghi_blocks\Traits\TableTrait;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\Helpers\FinancialLabel;
use Drupal\ghi_plans\PlanMetricResolver;
use Drupal\hpc_common\Helpers\BlockHelper;
use Drupal\hpc_common\Helpers\CommonHelper;
use Drupal\hpc_common\Helpers\ThemeHelper;
use Drupal\hpc_common\Plugin\HPCBlockMetadata;
use Drupal\hpc_common\Traits\RenderArrayTrait;
use Drupal\hpc_downloads\Interfaces\HPCDownloadExcelInterface;
use Drupal\hpc_downloads\Interfaces\HPCDownloadPNGInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a 'PlanCaseloadTrendsTable' block.
 */
#[Block(
  id: 'plan_caseload_trends_table',
  admin_label: new TranslatableMarkup('Caseload Trends Table'),
  category: new TranslatableMarkup('Plan elements'),
  context_definitions: [
    'node' => new EntityContextDefinition('entity:node', new TranslatableMarkup('Node')),
    'plan' => new EntityContextDefinition('entity:base_object', new TranslatableMarkup('Plan'), constraints: ['Bundle' => 'plan']),
  ]
)]
class PlanCaseloadTrendsTable extends GHIBlockBase implements FrontendTableBlockInterface, OverrideDefaultTitleBlockInterface, HPCDownloadExcelInterface, HPCDownloadPNGInterface, TrustedCallbackInterface {

  use PlanFootnoteTrait;
  use RenderArrayTrait;
  use TableTrait;
  use TableSoftLimitTrait;

  const DEFAULT_MAX_YEARS = 10;

  /**
   * Configuration containing global block settings.
   */
  private const BLOCK_SETTINGS_CONFIG = 'ghi_blocks.block_settings';

  /**
   * Configuration controlling whether unreleased GHO plans may be displayed.
   */
  private const INCLUDE_UNRELEASED_GHO_SETTING = 'caseload_trends_include_unreleased_gho';

  /**
   * The plan manager.
   *
   * @var \Drupal\ghi_plans\PlanManager
   */
  protected $planManager;

  /**
   * The section manager.
   *
   * @var \Drupal\ghi_sections\SectionManager
   */
  protected $sectionManager;

  /**
   * The source-aware plan metric resolver.
   */
  protected PlanMetricResolver $planMetricResolver;

  /**
   * {@inheritdoc}
   */
  public static function metadata(): ?HPCBlockMetadata {
    return new HPCBlockMetadata(
      defaultTitle: 'Evolution of the humanitarian response',
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    /** @var \Drupal\ghi_blocks\Plugin\Block\Plan\PlanCaseloadTrendsTable $instance */
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->planManager = $container->get('ghi_plans.manager');
    $instance->sectionManager = $container->get('ghi_sections.manager');
    $instance->planMetricResolver = $container->get('ghi_plans.plan_metric_resolver');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultTitle() {
    $title = parent::getDefaultTitle();
    // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
    return $title ? $this->t((string) $title, [], $this->buildPlanTranslationOptions($this->getCurrentPlanObject())) : $title;
  }

  /**
   * {@inheritdoc}
   */
  public function buildContent() {
    if ($this->isPreview()) {
      // Just return the table if in preview mode.
      return $this->buildTable();
    }

    // Public rendering starts with a limited preview and lazy-loads all rows.
    $table = $this->buildTable($this->getBlockConfig()['soft_limit']);
    if (empty($table)) {
      return NULL;
    }

    // We return a lazy builder render array together with the actual
    // size-limited table to be used as a preview until the lazy-loader builds
    // the entire table. There is also logic in
    // themes/custom/common_design_subtheme/js/common.js to add the expand
    // button in a disabled state if the table will eventually be bigger than
    // what is defined as the soft limit.
    $build = [
      '#lazy_builder' => [
        static::class . '::lazyBuildTable',
        [
          $this->getPluginId(),
          $this->getUuid(),
          $this->getLayoutPageUri(),
        ],
      ],
      '#create_placeholder' => TRUE,
      '#cache' => [
        // Cache this per url and query to also capture the block settings.
        'contexts' => $this->getCacheContexts(),
        'tags' => $this->getCacheTags(),
        'max-age' => $this->getCacheMaxAge(),
        // Adding these cache keys here will trigger autoplaceholdering.
        'keys' => [
          $this->getLayoutPageUri(),
          \Drupal::request()->query->get('bs'),
        ],
      ],
      '#lazy_builder_preview' => $table,
    ];
    // The preview is stored in a render property rather than as an element
    // child, so propagate its dependencies to the surrounding placeholder.
    CacheableMetadata::createFromRenderArray($table)->applyTo($build);
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    $settings = CacheableMetadata::createFromObject($this->config(self::BLOCK_SETTINGS_CONFIG));
    return Cache::mergeTags(parent::getCacheTags(), $settings->getCacheTags());
  }

  /**
   * Lazy builder callback for the complete trends table.
   *
   * @param string $plugin_id
   *   The plugin id of this block plugin.
   * @param string $block_uuid
   *   The uuid of this block plugins instance.
   * @param string $uri
   *   The current page uri.
   *
   * @return array
   *   A render array representing the tables.
   */
  public static function lazyBuildTable($plugin_id, $block_uuid, $uri) {
    /** @var \Drupal\ghi_blocks\Plugin\Block\Plan\PlanCaseloadTrendsTable $block_instance */
    $block_instance = BlockHelper::getBlockInstance($uri, $plugin_id, $block_uuid);
    if (!$block_instance) {
      return [];
    }
    $table = $block_instance->buildTable();

    // Reset the static caches to prevent memory issues. Lazy load callbacks
    // are part of the same main thread that renders the page. Given that there
    // can be an arbitrarily high number of these calls, especially on logframe
    // pages, we need to account for that by keeping memory under control. So
    // better to lose a bit of performance when it comes to lazy loading the
    // tables, than running into a memory issue and not showing some of the
    // tables at all.
    drupal_static_reset();

    return $table;
  }

  /**
   * Build the render array for the table.
   *
   * @param int|null $limit
   *   An optional limit for the number of table rows.
   *
   * @return array|null
   *   A render array for the table, or NULL when no source data is available.
   */
  public function buildTable(?int $limit = NULL) {
    $table = $this->buildTableData($limit);
    if (empty($table)) {
      return NULL;
    }
    $build = [
      '#theme' => 'table',
      '#header' => $table['header'],
      '#rows' => $table['rows'],
      '#progress_groups' => TRUE,
      '#sortable' => TRUE,
      '#soft_limit' => $this->getBlockConfig()['soft_limit'],
      '#soft_limit_show_disabled' => count($this->getRelatedPlans()) > $this->getBlockConfig()['soft_limit'],
      '#block_id' => $this->getBlockId(),
    ];
    // The public lazy callback builds this table without doBuildContent().
    // Configure it here so previews and replacement tables use the same layout.
    $this->applyFrontendTableConfiguration($build);
    $table['cacheability']->applyTo($build);
    return $build;
  }

  /**
   * Build the table data for this element.
   *
   * @param int|null $limit
   *   An optional limit for the table rows.
   *
   * @return array|null
   *   The table header, rows and their cacheability metadata.
   */
  private function buildTableData(?int $limit = NULL) {
    $cacheability = new CacheableMetadata();
    $data = $this->buildSourceData($limit, $cacheability);
    if (empty($data)) {
      return NULL;
    }

    $plan_object = $this->getCurrentPlanObject();
    $t_options = $this->buildPlanTranslationOptions($plan_object);
    $financial_t_options = $this->buildPlanTranslationOptions($plan_object, FinancialLabel::TRANSLATION_CONTEXT);

    $header = [
      'year' => $this->buildHeaderColumn($this->t('Year', [], $t_options), 'number'),
      'plan_type' => [
        'data' => $this->t('Type', [], $t_options),
        'class' => 'sorttable-alpha',
      ],
      'in_need' => $this->buildHeaderColumn($this->t('People in need', [], $t_options), 'amount'),
      'target' => $this->buildHeaderColumn($this->t('People targeted', [], $t_options), 'amount'),
      'prioritized_target' => $this->buildHeaderColumn($this->t('People prioritized', [], $t_options), 'amount'),
      'target_percent' => $this->buildHeaderColumn($this->t('People targeted (%)', [], $t_options), 'amount'),
      'reached' => $this->buildHeaderColumn($this->t('People reached', [], $t_options), 'amount'),
      'reached_percent' => $this->buildHeaderColumn($this->t('People reached (%)', [], $t_options), 'amount'),
      'requirements' => $this->buildHeaderColumn($this->t('Requirements', [], $financial_t_options), 'currency'),
      'prioritized_requirements' => $this->buildHeaderColumn($this->t('Prioritized requirements', [], $financial_t_options), 'currency'),
      'funding' => $this->buildHeaderColumn($this->t('Funding', [], $t_options), 'currency'),
      'coverage' => $this->buildHeaderColumn($this->t('% Funded', [], $t_options), 'percentage'),
    ];
    $rows = [];

    $theme_options = [
      'decimals' => 1,
      'decimal_format' => $plan_object?->getDecimalFormat(),
    ];

    foreach ($data as $item) {
      $row = [
        'year' => [
          'data' => $item['year'],
          'data-raw-value' => $item['year'],
          'data-column-type' => 'string',
        ],
        'plan_type' => [
          'data' => array_filter([
            $item['plan_type_link'],
            $item['plan_type_tooltip'] ? [
              '#theme' => 'hpc_tooltip',
              '#tooltip' => $this->t('This plan is not included in the GHO totals', [], $t_options),
              '#class' => 'gho-included-tooltip',
              '#tag_content' => [
                '#theme' => 'hpc_icon',
                '#icon' => 'warning',
                '#tag' => 'span',
              ],
            ] : NULL,
          ]),
          'data-raw-value' => $item['plan_type'],
          'data-column-type' => 'string',
        ],
        'in_need' => [
          'data' => [
            $this->buildRenderArray('hpc_amount', $item['in_need'] ?? FALSE, $theme_options),
            $this->buildFootnoteTooltip($item['footnotes'], 'in_need'),
          ],
          'data-raw-value' => $item['in_need'] ?? 0,
          'data-column-type' => 'amount',
          'data-progress-group' => 'people',
          'export_value' => $item['in_need'],
          'export_commentary' => $this->getFootnoteForProperty($item['footnotes'], 'in_need'),
        ],
        'target' => [
          'data' => [
            $this->buildRenderArray('hpc_amount', $item['target'] ?? FALSE, $theme_options),
            $this->buildFootnoteTooltip($item['footnotes'], 'target'),
          ],
          'data-raw-value' => $item['target'] ?? 0,
          'data-column-type' => 'amount',
          'data-progress-group' => 'people',
          'export_value' => $item['target'],
          'export_commentary' => $this->getFootnoteForProperty($item['footnotes'], 'target'),
        ],
        'prioritized_target' => [
          'data' => [
            $this->buildRenderArray('hpc_amount', $item['prioritized_target'] ?? FALSE, $theme_options),
            $this->buildFootnoteTooltip($item['footnotes'], 'prioritized_target'),
          ],
          'data-raw-value' => $item['prioritized_target'] ?? 0,
          'data-column-type' => 'amount',
          'data-progress-group' => 'people',
          'export_value' => $item['prioritized_target'],
          'export_commentary' => $this->getFootnoteForProperty($item['footnotes'], 'prioritized_target'),
        ],
        'target_percent' => [
          'data' => $this->buildRenderArray('hpc_percent', $item['target_percent'] ?? FALSE, $theme_options),
          'data-raw-value' => $item['target_percent'] ?? 0,
          'data-column-type' => 'percentage',
          'data-progress-group' => 'coverage',
          'export_value' => $item['target_percent'],
        ],
        'reached' => [
          'data' => $this->buildRenderArray('hpc_amount', $item['reached'] ?? FALSE, $theme_options),
          'data-raw-value' => $item['reached'] ?? 0,
          'data-column-type' => 'amount',
          'data-progress-group' => 'people',
          'export_value' => $item['reached'],
        ],
        'reached_percent' => [
          'data' => $this->buildRenderArray('hpc_percent', $item['reached_percent'] ?? FALSE, $theme_options),
          'data-raw-value' => $item['reached_percent'] ?? 0,
          'data-column-type' => 'percentage',
          'data-progress-group' => 'coverage',
          'export_value' => $item['reached_percent'],
        ],
        'requirements' => [
          'data' => [
            $this->buildRenderArray('hpc_currency', $item['requirements'] ?? FALSE, $theme_options),
            $this->buildFootnoteTooltip($item['footnotes'], 'requirements'),
          ],
          'data-raw-value' => $item['requirements'] ?? 0,
          'data-column-type' => 'currency',
          'data-progress-group' => 'financial',
          'export_value' => $item['requirements'],
          'export_commentary' => $this->getFootnoteForProperty($item['footnotes'], 'requirements'),
        ],
        'prioritized_requirements' => [
          'data' => [
            $this->buildRenderArray('hpc_currency', $item['prioritized_requirements'] ?? FALSE, $theme_options),
            $this->buildFootnoteTooltip($item['footnotes'], 'prioritized_requirements'),
          ],
          'data-raw-value' => $item['prioritized_requirements'] ?? 0,
          'data-column-type' => 'currency',
          'data-progress-group' => 'financial',
          'export_value' => $item['prioritized_requirements'],
          'export_commentary' => $this->getFootnoteForProperty($item['footnotes'], 'prioritized_requirements'),
        ],
        'funding' => [
          'data' => [
            $this->buildRenderArray('hpc_currency', $item['funding'] ?? FALSE, $theme_options),
            $this->buildFootnoteTooltip($item['footnotes'], 'funding'),
          ],
          'data-raw-value' => $item['funding'] ?? 0,
          'data-column-type' => 'currency',
          'data-progress-group' => 'financial',
          'export_value' => $item['funding'],
          'export_commentary' => $this->getFootnoteForProperty($item['footnotes'], 'funding'),
        ],
        'coverage' => [
          'data' => $this->buildRenderArray('hpc_percent', $item['coverage'] ?? FALSE, $theme_options),
          'data-raw-value' => $item['coverage'] ?? 0,
          'data-column-type' => 'percentage',
          'data-progress-group' => 'coverage',
          'export_value' => $item['coverage'],
        ],
      ];
      $rows[] = $row;
    }

    if (empty($rows)) {
      return NULL;
    }

    $column_defaults = $this->getConfigurationDefaults()['columns'];
    $columns = $this->getBlockConfig()['columns'] ?? $column_defaults;
    $visible_columns = array_filter($columns) ?: array_fill_keys(array_keys($columns), TRUE);
    foreach (array_keys(array_diff_key($column_defaults, $visible_columns)) as $key) {
      unset($header[$key]);
      foreach ($rows as &$row) {
        if (!isset($row['data'])) {
          unset($row[$key]);
        }
        else {
          unset($row['data'][$key]);
        }
      }
    }

    // Now fill in missing years.
    $years = array_unique(array_map(function ($item) {
      return $item['year'];
    }, $data));
    $range = range(min($years), max($years));
    $plan_rows = $rows;
    $rows = [];
    foreach (array_reverse($range) as $year) {
      if (in_array($year, $years)) {
        $rows = array_merge($rows, array_filter($plan_rows, function ($item) use ($year) {
          return $item['year']['data'] == $year;
        }));
      }
      else {
        $rows[] = [
          'data' => [
            'year' => [
              'data' => $year,
              'data-raw-value' => $year,
              'data-column-type' => 'string',
            ],
            'plan_type' => [
              'data' => [
                '#type' => 'html_tag',
                '#tag' => 'em',
                '#attributes' => [
                  'class' => ['no-plan'],
                ],
                '#value' => $this->t('There was no plan in this year.', [], $t_options),
              ],
              'data-raw-value' => (string) $this->t('There was no plan in this year.', [], $t_options),
              'data-sort-value' => -1,
              'colspan' => count($visible_columns) + 1,
            ],
          ],
          'class' => 'empty no-plan',
        ];
      }
    }

    return [
      'header' => $header,
      'rows' => ThemeHelper::applyTableNumberFormatting($rows),
      'cacheability' => $cacheability,
    ];
  }

  /**
   * Build the source data for this element.
   *
   * @param int|null $limit
   *   An optional limit for the number of plans to retrieve.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Cacheability metadata to update with source dependencies.
   *
   * @return array|null
   *   An array with data or NULL.
   */
  private function buildSourceData(?int $limit = NULL, ?CacheableMetadata $cacheability = NULL) {
    $cacheability ??= new CacheableMetadata();
    $cacheability->addCacheableDependency($this->config(self::BLOCK_SETTINGS_CONFIG));
    $related_plans = $this->getRelatedPlans();
    if (empty($related_plans)) {
      return NULL;
    }

    // All related plans affect row availability and the soft-limit state, even
    // when this build renders only the limited preview.
    foreach ($related_plans as $plan) {
      $cacheability->addCacheableDependency($plan);
    }

    // Resolve all values in bulk. Unless explicitly overridden, every plan
    // keeps its own source setting so a historical series can mix sources.
    $metrics_by_plan = $this->planMetricResolver->resolve($related_plans, $this->getSourceOverride(), $this->getRevisionOverride());
    // Retain tags even for empty metric sets so a later remote value can
    // invalidate a table that currently displays no data for that plan.
    foreach ($metrics_by_plan as $metrics) {
      $cacheability->addCacheTags($metrics->getCacheTags());
    }

    // When explicitly enabled, GHO data may precede the plan's release, but
    // only when Fabric provides actual source values for the row.
    $include_unreleased_gho = $this->includeUnreleasedGhoPlans();
    $related_plans = array_filter($related_plans, function (Plan $plan) use ($metrics_by_plan, $include_unreleased_gho): bool {
      $metrics = $metrics_by_plan[$plan->getSourceId()] ?? NULL;
      return $metrics && ($plan->isReleased() || ($include_unreleased_gho && $metrics->getSource() === Plan::DATA_SOURCE_GHO && $metrics->hasSourceValues()));
    });
    if (empty($related_plans)) {
      return NULL;
    }

    if ($limit !== NULL) {
      $related_plans = array_slice($related_plans, 0, $limit, TRUE);
    }

    // Collect the plan types per year to see if we need to add information to
    // distinguish different plans in the same year.
    $plan_data = [];
    $plan_types = [];
    foreach ($related_plans as $plan) {
      $plan_year = $plan->getYear();
      $plan_type = $plan->getPlanType()->getAbbreviation();
      $plan_types[$plan_year][$plan_type] = !empty($plan_types[$plan_year][$plan_type]) ? $plan_types[$plan_year][$plan_type] + 1 : 1;
    }

    foreach ($related_plans as $plan) {
      $plan_id = $plan->getSourceId();
      $metrics = $metrics_by_plan[$plan_id] ?? NULL;
      if (!$metrics) {
        continue;
      }
      $plan_year = $plan->getYear();
      $plan_type = $plan->getPlanType()->getAbbreviation();

      // Set up the plan type label to distinguish years with multiple plans of
      // the same type.
      $plan_type_label = $plan_types[$plan_year][$plan_type] > 1 ? $plan_type . ' - ' . $plan->getShortName() : $plan_type;

      $in_need = $metrics->get('in_need');
      $target = $metrics->get('target');
      $prioritized_target = $metrics->get('prioritized_target');
      $reached = $metrics->get('latest_reach');
      $requirements = $metrics->get('requirements');
      $prioritized_requirements = $metrics->get('prioritized_requirements');
      $funding = $metrics->get('funding');

      // See if there is a section for this plan.
      $section = $this->sectionManager->loadSectionForBaseObject($plan);
      $section_access = $section?->access('view', NULL, TRUE);
      if ($section) {
        $cacheability->addCacheableDependency($section);
        $cacheability->addCacheableDependency($section_access);
      }

      $plan_data[] = [
        'year' => $plan_year,
        'plan_type' => $plan_type_label,
        'plan_type_link' => $section_access?->isAllowed() ? $section->toLink($plan_type_label)->toRenderable() : ['#markup' => $plan_type_label],
        'plan_type_tooltip' => !$plan->isPartOfGho(),
        'in_need' => $in_need,
        'target' => $target,
        'prioritized_target' => $prioritized_target,
        'target_percent' => $target !== NULL && $in_need !== NULL ? CommonHelper::calculateRatio($target, $in_need) * 100 : NULL,
        'reached' => $reached,
        'reached_percent' => $reached !== NULL && $target !== NULL ? CommonHelper::calculateRatio($reached, $target) * 100 : NULL,
        'requirements' => $requirements,
        'prioritized_requirements' => $prioritized_requirements,
        'funding' => $funding,
        'coverage' => $requirements !== NULL && $funding !== NULL ? CommonHelper::calculateRatio($funding, $requirements) * 100 : NULL,
        'footnotes' => $plan ? $this->getFootnotesForPlanBaseobject($plan) : NULL,
      ];
    }
    return $plan_data;
  }

  /**
   * Get the related plans for this element.
   *
   * @return \Drupal\ghi_plans\Entity\Plan[]
   *   An array of plan base objects keyed by Fabric source ID.
   */
  private function getRelatedPlans() {
    $section = $this->getCurrentSectionNode();
    $plan_object = $section?->getBaseObject();
    if (!$plan_object instanceof Plan) {
      $plan_object = $this->getCurrentPlanObject();
    }
    $related_plans = $plan_object ? $this->planManager->getRelatedPlans($plan_object) : [];

    // Filter out plans without a plan type.
    $related_plans = array_filter($related_plans, function (Plan $plan) {
      return $plan->getPlanType() !== NULL;
    });
    // Unreleased plans are hidden unless the global safety switch explicitly
    // permits plans whose effective source is GHO.
    $source_override = $this->getSourceOverride();
    $include_unreleased_gho = $this->includeUnreleasedGhoPlans();
    $related_plans = array_filter($related_plans, function (Plan $plan) use ($source_override, $include_unreleased_gho): bool {
      $source = $source_override ?? $plan->getPlanDataSource();
      return !$plan->isRestricted() && ($plan->isReleased() || ($include_unreleased_gho && $source === Plan::DATA_SOURCE_GHO));
    });
    // Initially sort by descending year.
    uasort($related_plans, function ($a, $b) {
      return strnatcasecmp($b->getYear(), $a->getYear());
    });

    $plans_by_source_id = [];
    foreach ($related_plans as $related_plan) {
      if ($related_plan->getSourceId()) {
        $plans_by_source_id[$related_plan->getSourceId()] = $related_plan;
      }
    }
    return $plans_by_source_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigurationDefaults() {
    return [
      'columns' => [
        'in_need' => 'in_need',
        'target' => 'target',
        'prioritized_target' => 0,
        'target_percent' => 0,
        'reached' => 0,
        'reached_percent' => 0,
        'requirements' => 'requirements',
        'prioritized_requirements' => 0,
        'funding' => 'funding',
        'coverage' => 'coverage',
      ],
      'soft_limit' => NULL,
      'data_source' => 'default',
      'gho_revision' => Plan::GHO_REVISION_AUTO,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getConfigForm(array $form, FormStateInterface $form_state) {
    $financial_options = ['context' => FinancialLabel::TRANSLATION_CONTEXT];
    $form['columns'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Columns'),
      '#description' => $this->t('Select the columns to display in the table. If no column is checked, all will be displayed'),
      '#options' => [
        'in_need' => $this->t('People in need'),
        'target' => $this->t('People targeted'),
        'prioritized_target' => $this->t('People prioritized'),
        'target_percent' => $this->t('People targeted (%)'),
        'reached' => $this->t('People reached'),
        'reached_percent' => $this->t('People reached (%)'),
        'requirements' => FinancialLabel::withCurrencyUnit($this->t('Requirements', [], $financial_options)),
        'prioritized_requirements' => FinancialLabel::withCurrencyUnit($this->t('Prioritized requirements', [], $financial_options)),
        'funding' => FinancialLabel::withCurrencyUnit($this->t('Funding')),
        'coverage' => $this->t('% Funded'),
      ],
      '#default_value' => $this->getDefaultFormValueFromFormState($form_state, 'columns'),
    ];
    $form['soft_limit'] = $this->buildSoftLimitFormElement($this->getDefaultFormValueFromFormState($form_state, 'soft_limit') ?? self::DEFAULT_MAX_YEARS, 3, 10);
    $form['soft_limit']['#description'] = $this->t('Choose how many lines will be shown initially. If there is more data, the table can be expanded by the user.') . ' ' . $form['soft_limit']['#description'];
    $form['data_source'] = [
      '#type' => 'select',
      '#title' => $this->t('Plan metric source'),
      '#options' => [
        'default' => $this->t("Use each plan's setting"),
        Plan::DATA_SOURCE_PLAN => $this->t('Country Module'),
        Plan::DATA_SOURCE_GHO => $this->t('GHO'),
      ],
      '#default_value' => $this->getDefaultFormValueFromFormState($form_state, 'data_source') ?? 'default',
      '#description' => $this->t('An override pins the component to the selected source. A GHO pin uses the revision selected below.'),
    ];
    $revision = $this->getDefaultFormValueFromFormState($form_state, 'gho_revision');
    $revision_options = Plan::getGhoRevisionOptions();
    $form['gho_revision'] = [
      '#type' => 'select',
      '#title' => $this->t('GHO data revision'),
      '#options' => $revision_options,
      '#default_value' => isset($revision_options[$revision ?? '']) ? $revision : Plan::GHO_REVISION_AUTO,
      '#required' => TRUE,
      '#description' => $this->t('Select the revision for every plan in this component, independently of the plan settings. Auto selects each metric from the first available revision: Plan Revised, Plan Original, GHO Revised, then GHO Original. Explicit selections leave missing metrics empty.'),
      '#states' => [
        'visible' => [':input[name$="[data_source]"]' => ['value' => Plan::DATA_SOURCE_GHO]],
      ],
    ];
    return $form;
  }

  /**
   * Gets the optional component-level source pin.
   *
   * NULL keeps the source configured on each historical plan.
   */
  private function getSourceOverride(): ?string {
    $source = $this->getBlockConfig()['data_source'] ?? '';
    return Plan::isValidDataSource($source) ? $source : NULL;
  }

  /**
   * Gets a valid revision override only for a component pinned to GHO.
   */
  private function getRevisionOverride(): ?string {
    if ($this->getSourceOverride() !== Plan::DATA_SOURCE_GHO) {
      return NULL;
    }
    $revision = $this->getBlockConfig()['gho_revision'] ?? Plan::GHO_REVISION_AUTO;
    return isset(Plan::getGhoRevisionOptions()[$revision]) ? $revision : Plan::GHO_REVISION_AUTO;
  }

  /**
   * Whether the global safety switch permits unreleased GHO plans.
   */
  private function includeUnreleasedGhoPlans(): bool {
    return (bool) $this->config(self::BLOCK_SETTINGS_CONFIG)->get(self::INCLUDE_UNRELEASED_GHO_SETTING);
  }

  /**
   * {@inheritdoc}
   */
  public function buildDownloadData() {
    $table_data = $this->buildTableData();
    return $table_data ? [
      'header' => $table_data['header'],
      'rows' => $table_data['rows'],
    ] : $table_data;
  }

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return array_merge(parent::trustedCallbacks(), [
      'lazyBuildTable',
    ]);
  }

}
