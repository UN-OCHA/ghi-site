<?php

namespace Drupal\ghi_plans;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\ghi_plans\Entity\Plan;

/**
 * Builds the read-only plan data views on the GHO year-management page.
 */
class GhoYearPreviewBuilder {

  use StringTranslationTrait;

  /**
   * Constructs the preview builder.
   */
  public function __construct(private readonly GhoYearPreview $preview, TranslationInterface $string_translation) {
    $this->setStringTranslation($string_translation);
  }

  /**
   * Builds source inventory or a preview of globally visible plan figures.
   */
  public function build(GhoYear $year, string $view = 'gho', string $preview = 'plans'): array {
    $publication = $view === 'publication';
    $build = [
      '#cache' => ['max-age' => 0, 'contexts' => ['url.query_args:view', 'url.query_args:preview', 'user.permissions']],
      '#attached' => ['library' => ['ghi_gho/admin']],
    ];
    $build['description'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $publication
        ? $this->t('Preview the plan table and GHO key figures before publishing.')
        : $this->t('Imported GHO figures for this year. A dash means no data.'),
    ];
    if ($publication) {
      $preview_links = [];
      foreach (['plans' => $this->t('Plan table'), 'figures' => $this->t('Key figures')] as $key => $label) {
        $preview_links[$key] = [
          'title' => $label,
          'url' => Url::fromRoute('entity.gho_year.canonical', ['gho_year' => $year->id()], [
            'query' => ['view' => 'publication', 'preview' => $key],
          ]),
          'attributes' => ($key === 'figures') === ($preview === 'figures') ? ['aria-current' => 'page'] : [],
        ];
      }
      $build['preview_tabs'] = [
        '#type' => 'html_tag',
        '#tag' => 'nav',
        '#attributes' => ['aria-label' => $this->t('Publication preview views')],
        'links' => [
          '#theme' => 'links',
          '#links' => $preview_links,
          '#attributes' => ['class' => ['ghi-gho-views', 'ghi-gho-views--secondary']],
        ],
      ];
    }
    $data = $this->preview->getData($year);
    if ($publication && $data['plans'] && !array_filter($data['plans'], fn (Plan $plan): bool => $plan->getPlanDataSource() !== Plan::DATA_SOURCE_GHO || $plan->getEffectivePrioritizedDataSource() !== Plan::DATA_SOURCE_GHO)) {
      $build['description']['#value'] = $this->t('These plans all use GHO. The Plan table and Key figures use Adjusted values where available, with Full values as a fallback, matching public figures.');
    }
    $columns = [
      'plan' => $this->t('Plan'),
      'in_need' => $this->t('People in need'),
      'target' => $this->t('People targeted'),
      'prioritized_target' => $this->t('People prioritized'),
      'requirements' => $this->t('Requirements ($)'),
      'prioritized_requirements' => $this->t('Prioritized requirements ($)'),
    ];
    if ($publication) {
      $columns['funding'] = $this->t('FTS funding ($)');
    }
    $metrics = array_keys(array_diff_key($columns, ['plan' => TRUE]));
    $columns['data_status'] = $publication ? $this->t('Metric sources') : $this->t('Data availability');
    $rows = [];
    $excluded = [];
    $with_data = 0;
    $gho_contributors = 0;
    $countries = [];
    $totals = array_fill_keys($metrics, NULL);
    $names = [];
    foreach ($data['plans'] as $id => $plan) {
      $names[$id] = trim($plan->getShortName() ?? '') ?: (string) $plan->label();
    }
    asort($names, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($names as $id => $label) {
      $plan = $data['plans'][$id];
      $row_id = 'gho-plan-' . $id;
      $name = [
        '#type' => 'component',
        '#component' => 'ghi_gho:plan-name',
        '#props' => ['name' => $label],
      ];
      if ($plan_type = $plan->getPlanType()) {
        $name['#slots']['plan_type'] = [
          '#theme' => 'hpc_tooltip',
          '#tooltip' => $plan_type->label(),
          '#tag' => 'span',
          '#tag_content' => $plan_type->getAbbreviation(),
          '#class' => ['gin-status', 'ghi-gho-plan-name__type'],
        ];
      }
      if ($publication && $plan->access('update')) {
        $destination = Url::fromRoute('entity.gho_year.canonical', ['gho_year' => $year->id()], [
          'query' => ['view' => 'publication', 'preview' => $preview],
          'fragment' => $row_id,
        ])->toString();
        $name['#slots']['edit'] = $plan->toLink($this->t('Edit plan settings'), 'edit-form', [
          'query' => ['destination' => $destination],
          'attributes' => ['aria-label' => $this->t('Edit settings for @plan', ['@plan' => $label])],
        ])->toRenderable();
      }
      if ($publication && $this->preview->getExclusionReasons($plan)) {
        $excluded[] = [
          'id' => $row_id,
          'plan' => $name,
          'reason' => (string) $this->t('“Visible on global pages” is disabled.'),
        ];
        continue;
      }
      $values = $data[$publication ? 'configured' : 'gho'][$id];
      $row = ['id' => $row_id, 'plan' => $name];
      $missing = 0;
      foreach ($metrics as $metric) {
        $value = $values->get($metric);
        $missing += $value === NULL;
        $row[$metric] = $value === NULL ? '—' : number_format($value, 0, '.', ',');
        if ($publication && $plan->isPartOfGho()) {
          $aggregate = $data['aggregate'][$id]->get($metric);
          if ($aggregate !== NULL) {
            $totals[$metric] = ($totals[$metric] ?? 0) + $aggregate;
          }
        }
      }
      $with_data += $missing < count($metrics);
      $gho_contributors += $plan->isPartOfGho();
      if ($publication && $plan->isPartOfGho()) {
        foreach ($plan->getCountries() as $country) {
          $countries[$country->id()] = TRUE;
        }
      }
      if ($publication) {
        $sources = Plan::getDataSourceOptions();
        $row['data_status'] = $plan->getPlanDataSource() === $plan->getEffectivePrioritizedDataSource()
          ? (string) $sources[$plan->getPlanDataSource()]
          : (string) $this->t('@standard; prioritized: @prioritized', [
            '@standard' => $sources[$plan->getPlanDataSource()],
            '@prioritized' => $sources[$plan->getEffectivePrioritizedDataSource()],
          ]);
      }
      else {
        $row['data_status'] = (string) ($missing === count($metrics)
          ? $this->t('No figures')
          : ($missing ? $this->formatPlural($missing, '1 metric missing', '@count metrics missing') : $this->t('All figures available')));
      }
      $rows[] = $row;
    }
    // Each summary describes the rows in its own view, rather than mixing
    // year-wide counts with a filtered or otherwise smaller result set.
    $statistics = $publication ? [
      (string) $this->t('Plans shown') => count($rows),
      (string) $this->t('Plans excluded') => count($excluded),
      (string) $this->t('Plans in GHO totals') => $gho_contributors,
    ] : [
      (string) $this->t('Plans shown') => count($rows),
      (string) $this->t('With GHO figures') => $with_data,
      (string) $this->t('Without GHO figures') => count($rows) - $with_data,
    ];
    $build['summary'] = ['#type' => 'container', '#attributes' => ['class' => ['ghi-gho-statistics']]];
    foreach ($statistics as $label => $count) {
      $build['summary'][] = [
        '#type' => 'container',
        'count' => ['#type' => 'html_tag', '#tag' => 'strong', '#value' => (string) $count],
        'label' => ['#type' => 'html_tag', '#tag' => 'span', '#value' => $label],
      ];
    }
    $build['data'] = $this->buildTable($publication ? $this->t('Plans included in global views') : $this->t('GHO figures by plan'), $columns, $rows);
    if ($publication) {
      if ($preview === 'figures') {
        unset($build['data'], $build['summary']);
        $build['totals_description'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Totals include globally visible GHO plans. Adjusted figures prevent double-counting, so totals may differ from the sum of plan rows.'),
        ];
        $figures = $totals + ['plans' => $gho_contributors, 'countries' => count($countries)];
        $figure_labels = $columns + [
          'plans' => $this->t('Plans in the GHO'),
          'countries' => $this->t('Countries covered'),
        ];
        $build['figures'] = ['#type' => 'container', '#attributes' => ['class' => ['ghi-gho-key-figures']]];
        foreach ($figures as $metric => $value) {
          $build['figures'][$metric] = [
            '#type' => 'container',
            'value' => [
              '#type' => 'html_tag',
              '#tag' => 'strong',
              '#value' => $value === NULL ? '—' : number_format($value, 0, '.', ','),
            ],
            'label' => ['#type' => 'html_tag', '#tag' => 'span', '#value' => $figure_labels[$metric]],
          ];
        }
      }
      if ($excluded) {
        $build['excluded'] = [
          '#type' => 'details',
          '#title' => $this->formatPlural(count($excluded), '1 excluded plan', '@count excluded plans'),
          'table' => $this->buildTable($this->t('Plans excluded from global views'), [
            'plan' => $this->t('Plan'),
            'reason' => $this->t('Reason'),
          ], $excluded),
        ];
      }
    }
    return $build;
  }

  /**
   * Builds a table without introducing nested theme scroll containers.
   */
  private function buildTable(string|\Stringable $caption, array $columns, array $rows): array {
    return [
      '#type' => 'component',
      '#component' => 'ghi_gho:preview-table',
      '#props' => [
        'caption' => (string) $caption,
        'columns' => array_map('strval', $columns),
        'rows' => $rows,
        'empty' => (string) $this->t('No plans to show.'),
      ],
    ];
  }

}
