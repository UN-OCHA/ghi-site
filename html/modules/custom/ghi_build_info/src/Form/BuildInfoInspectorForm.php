<?php

namespace Drupal\ghi_build_info\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\ghi_build_info\BuildInfoManager;
use Drupal\ghi_build_info\Definition\BuildInfoCatalog;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Inspects HA capabilities with source-specific evidence kept under debugging.
 */
final class BuildInfoInspectorForm extends FormBase {

  /**
   * Constructs the inspector; the inherited trait must restore this service.
   */
  public function __construct(protected BuildInfoManager $manager) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('ghi_build_info.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'ghi_build_info_inspector';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = $this->manager->getProviderOptions();
    $provider = $this->selectValue($form_state, 'provider', $options, 'activityinfo');
    if ($form_state->get('selected_provider') !== NULL && $form_state->get('selected_provider') !== $provider) {
      $input = (array) $form_state->getUserInput();
      foreach (['source_id', 'definition_id', 'context_id'] as $name) {
        $form_state->unsetValue($name);
        unset($input[$name]);
      }
      $form_state->setUserInput($input);
    }
    $form_state->set('selected_provider', $provider);
    $form['provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Source'),
      '#options' => $options,
      '#default_value' => $provider,
    ];
    $sources = $this->manager->getSources($provider);
    $source_id = $provider === 'activityinfo'
      ? $this->selectValue($form_state, 'source_id', $sources)
      : (string) $form_state->getValue('source_id', '');
    $form['source_id'] = [
      '#type' => $provider === 'activityinfo' ? 'select' : 'number',
      '#title' => $provider === 'activityinfo' ? $this->t('Country module') : $this->t('Fabric plan ID'),
      '#default_value' => $source_id,
      '#min' => 1,
    ];
    if ($provider === 'activityinfo') {
      $form['source_id']['#options'] = $sources;
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Inspect'),
      '#button_type' => 'primary',
    ];
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'ghi_build_info/inspector';
    if ($source_id === '') {
      $form['status'] = ['#plain_text' => $this->t('No source selected.')];
      return $form;
    }
    try {
      $catalog = $this->manager->getCatalog($provider, $source_id);
    }
    catch (\Exception $exception) {
      $this->getLogger('ghi_build_info')->warning('Build-information inspection failed: @message', ['@message' => $exception->getMessage()]);
      $catalog = NULL;
    }
    if (!$catalog) {
      $form['status'] = ['#plain_text' => $this->t('Build information is unavailable for that source.')];
      return $form;
    }
    $definition_options = [];
    $labels = array_count_values(array_map(fn ($definition) => $definition->label(), $catalog->getDefinitions()));
    foreach ($catalog->getDefinitions() as $id => $definition) {
      $label = $definition->label();
      if ($labels[$label] > 1) {
        $label = $this->formatPlural(count($definition->getFields()), '@label (1 figure)', '@label (@count figures)', ['@label' => $label]);
      }
      $definition_options[$id] = $label;
    }
    $definition_options = $this->uniqueLabels($definition_options);
    $definition_id = $this->selectValue($form_state, 'definition_id', $definition_options);
    $form['definition_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Attachment setup'),
      '#options' => $definition_options,
      '#default_value' => $definition_id,
    ];
    $definition = $catalog->getDefinition($definition_id);
    if (!$definition) {
      return $form;
    }
    $data = $definition->toArray();
    $contexts = $catalog->getContexts($definition_id);
    $context_options = [];
    foreach ($contexts as $id => $context) {
      $frequencies = array_unique(array_map(fn (array $calendar) => $this->calendarLabel($calendar['frequency']), $catalog->getCalendars($id)));
      $usage = $context['assigned']
        ? $this->formatPlural(count($context['attachment_ids']), '1 attachment', '@count attachments')
        : $this->t('Unused template');
      $breakdowns = array_unique(array_column($context['breakdowns'] ?? [], 'label'));
      $context_options[$id] = $this->t('@usage: @calendar; @breakdowns', [
        '@usage' => $usage,
        '@calendar' => $frequencies ? implode(', ', $frequencies) : $this->t('Calendar not assigned'),
        '@breakdowns' => $breakdowns ? implode(', ', $breakdowns) : $this->t('No assigned breakdowns'),
      ]);
    }
    $context_options = $this->uniqueLabels($context_options);
    $context_id = $this->selectValue($form_state, 'context_id', $context_options);
    $form['context_id'] = count($contexts) > 1 ? [
      '#type' => 'select',
      '#title' => $this->t('Reporting and breakdown settings'),
      '#options' => $context_options,
      '#default_value' => $context_id,
    ] : ['#type' => 'value', '#value' => $context_id];
    $context = $catalog->getContext($context_id);
    $form['summary'] = [
      '#theme' => 'item_list',
      '#attributes' => ['class' => ['build-info-summary']],
      '#items' => [
        ['#plain_text' => $data['entity_types'] ? $this->t('Applies to: @types', ['@types' => implode(', ', $data['entity_types'])]) : $this->t('Applicability not specified')],
        ['#plain_text' => $provider === 'legacy' ? $this->t('Existing Fabric prototype') : ($context['assigned'] ? $this->formatPlural(count($context['attachment_ids']), 'Used by 1 attachment', 'Used by @count attachments') : $this->t('Unused template setup'))],
        ['#plain_text' => $provider === 'activityinfo' ? $this->t('Fabric value mappings unverified') : $this->t('Existing value reader unchanged')],
      ],
    ];
    $field_rows = [];
    $fields = $definition->getFields();
    $phase_order = ['planning' => 0, 'monitoring' => 1, 'needs' => 2];
    usort($fields, fn (array $a, array $b) => [
      $phase_order[$a['phase']] ?? 3, $a['scope'], $a['key'],
    ] <=> [$phase_order[$b['phase']] ?? 3, $b['scope'], $b['key']]);
    foreach ($fields as $field) {
      $unit = $field['unit']['mode'] === 'attachment'
        ? $this->t('Per attachment')
        : ($field['unit']['label'] ?? $this->t('Not specified'));
      $field_rows[] = [
        $field['label'], $this->phaseLabel($field['phase']),
        $this->scopeLabel($field['scope']), $unit,
        $field['available'] ? $this->t('Defined') : $this->t('Needs review'),
      ];
    }
    $form['fields'] = $this->table([
      $this->t('Figure'), $this->t('Use'), $this->t('Level'),
      $this->t('Unit'), $this->t('Structure'),
    ], $field_rows);
    $form['periods'] = $this->buildCalendars($catalog, $context_id, $data['fields']);
    $form['breakdowns'] = ['#type' => 'details', '#title' => $this->t('Breakdowns'), '#open' => TRUE];
    if ($context['breakdowns'] === NULL) {
      $form['breakdowns']['status'] = ['#plain_text' => $this->t('Not provided by this metadata')];
    }
    else {
      $form['breakdowns']['table'] = $this->table([
        $this->t('Breakdown'), $this->t('Used for'), $this->t('Structure'),
      ], array_map(fn (array $breakdown) => [
        $breakdown['label'], $this->fieldUses($data['fields'], $breakdown['field_keys']),
        $breakdown['available'] ? $this->t('Defined') : $this->t('Needs review'),
      ], $context['breakdowns']));
    }
    $debug = $catalog->getDebugInfo($definition_id);
    $warnings = count($debug['source_catalog']['diagnostics'] ?? []);
    $profiles = $debug['source_catalog']['definitions'] ?? [];
    $evidence = [
      'source' => array_diff_key($debug['source_catalog'] ?? [], ['definitions' => TRUE]),
      'selected_source_profiles' => array_map(fn (array $profile) => [
        'id' => $profile['id'],
        'label' => $profile['label'],
        'context' => $profile['context'],
      ], $profiles),
      'bindings_and_source_details' => $profiles,
      'definition_sources' => $debug['definition_sources'] ?? [],
      'context_sources' => $debug['context_sources'] ?? [],
    ];
    $form['debug'] = [
      '#type' => 'details',
      '#title' => $warnings ? $this->formatPlural($warnings, 'Debugging details (1 source warning)', 'Debugging details (@count source warnings)') : $this->t('Debugging details'),
      '#open' => FALSE,
    ];
    $form['debug']['data'] = [
      '#type' => 'html_tag',
      '#tag' => 'pre',
      'text' => ['#plain_text' => json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRebuild();
  }

  /**
   * Clears stale dependent input before Drupal processes rebuilt selectors.
   */
  private function selectValue(FormStateInterface $form_state, string $name, array $options, ?string $default = NULL): string {
    $selected = (string) $form_state->getValue($name, $default ?? array_key_first($options) ?? '');
    if (!array_key_exists($selected, $options)) {
      $selected = (string) (array_key_first($options) ?? '');
      $input = (array) $form_state->getUserInput();
      unset($input[$name]);
      $form_state->setUserInput($input)->setValue($name, $selected);
    }
    return $selected;
  }

  /**
   * Distinguishes equal summaries without leaking model codes into selectors.
   */
  private function uniqueLabels(array $options): array {
    $seen = [];
    foreach ($options as $id => $label) {
      $ordinal = $seen[(string) $label] = ($seen[(string) $label] ?? 0) + 1;
      if ($ordinal > 1) {
        $options[$id] = $this->t('@label - set @number', ['@label' => $label, '@number' => $ordinal]);
      }
    }
    return $options;
  }

  /**
   * Shows each shared calendar once, keeping its field applicability.
   */
  private function buildCalendars(BuildInfoCatalog $catalog, string $context_id, array $fields): array {
    $build = ['#type' => 'details', '#title' => $this->t('Reporting periods'), '#open' => TRUE];
    $calendars = $catalog->getCalendars($context_id);
    if (!$calendars) {
      $requires_period = array_filter($fields, fn (array $field) => $field['phase'] !== 'planning');
      $build['status'] = ['#plain_text' => $requires_period ? $this->t('Calendar not assigned in this metadata') : $this->t('Not applicable')];
      return $build;
    }
    $rows = [];
    foreach ($calendars as $id => $calendar) {
      $field_keys = array_keys(array_filter(
        $catalog->getContext($context_id)['field_calendars'],
        fn (?array $keys) => in_array($id, $keys ?? [], TRUE),
      ));
      $rows[] = [
        $this->calendarLabel($calendar['frequency']), count($calendar['periods']),
        $this->fieldUses($fields, $field_keys),
      ];
    }
    $build['summary'] = $this->table([
      $this->t('Calendar'), $this->t('Dates'), $this->t('Used for'),
    ], $rows);
    foreach ($calendars as $id => $calendar) {
      $build[$id] = ['#type' => 'details', '#title' => $this->calendarLabel($calendar['frequency'])];
      $build[$id]['dates'] = $this->table([
        $this->t('Period or snapshot'), $this->t('From'), $this->t('To / as of'),
      ], array_map(fn (array $period) => [$period['code'], $period['start'] ?? '', $period['end']], $calendar['periods']));
    }
    return $build;
  }

  /**
   * Describes which phase/level pairs use a calendar or breakdown.
   */
  private function fieldUses(array $fields, array $keys): string {
    $uses = [];
    foreach ($fields as $field) {
      if (in_array($field['key'], $keys, TRUE)) {
        $uses[] = $this->t('@phase - @level', [
          '@phase' => $this->phaseLabel($field['phase']),
          '@level' => $this->scopeLabel($field['scope']),
        ]);
      }
    }
    return implode(', ', array_unique($uses));
  }

  /**
   * Returns human-readable phase labels without source process codes.
   */
  private function phaseLabel(string $phase): string {
    return (string) match ($phase) {
      'planning' => $this->t('Planning'),
      'monitoring' => $this->t('Monitoring'),
      'needs' => $this->t('Needs snapshot'),
      default => $this->t('Not specified'),
    };
  }

  /**
   * Returns human-readable field scope labels.
   */
  private function scopeLabel(string $scope): string {
    return (string) match ($scope) {
      'coordination' => $this->t('Coordination'),
      'partner' => $this->t('Project'),
      default => $this->t('Not specified'),
    };
  }

  /**
   * Returns human-readable calendar labels rather than source group codes.
   */
  private function calendarLabel(string $frequency): string {
    return (string) match ($frequency) {
      'monthly' => $this->t('Monthly reporting'),
      'quarterly' => $this->t('Quarterly reporting'),
      'yearly' => $this->t('Yearly reporting'),
      'month_end' => $this->t('Month-end snapshots'),
      default => $this->t('Reporting dates'),
    };
  }

  /**
   * Treats all source-supplied cells as plain text.
   */
  private function table(array $header, array $rows): array {
    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => array_map(fn (array $row) => array_map(fn ($cell) => ['data' => ['#plain_text' => $cell]], $row), $rows),
      '#empty' => $this->t('None configured'),
    ];
  }

}
