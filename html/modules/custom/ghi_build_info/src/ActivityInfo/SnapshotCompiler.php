<?php

namespace Drupal\ghi_build_info\ActivityInfo;

use Drupal\ghi_build_info\Definition\BuildInfoCatalog;
use Drupal\ghi_build_info\CatalogBuilder;

/**
 * Synthesizes inspection definitions without inventing Fabric fact bindings.
 */
final class SnapshotCompiler {

  private const ROLES = [
    'TGI' => 'target',
    'TGT' => 'target',
    'INN' => 'in_need',
    'MEA' => 'periodical_measure',
    'CME' => 'cumulative_measure',
    'REA' => 'periodical_reach',
    'CRE' => 'cumulative_reach',
    'PTI' => 'prioritized_target',
    'PTG' => 'prioritized_target',
    'PME' => 'prioritized_periodical_measure',
    'PCM' => 'prioritized_cumulative_measure',
    'PRE' => 'prioritized_periodical_reach',
    'PCR' => 'prioritized_cumulative_reach',
  ];

  /**
   * Constructs the source compiler and its consumer projection.
   */
  public function __construct(private readonly CatalogBuilder $catalogBuilder = new CatalogBuilder()) {}

  /**
   * Builds profiles from selected models and previews of unused metric models.
   *
   * @param array $module
   *   A sanitized module snapshot, never a production Fabric catalog.
   * @param string $fetched_at
   *   The snapshot retrieval timestamp.
   *
   * @return \Drupal\ghi_build_info\Definition\BuildInfoCatalog
   *   Source-only metadata suitable for adapter and configuration testing.
   */
  public function compile(array $module, string $fetched_at): BuildInfoCatalog {
    foreach (['id', 'label', 'version', 'tables', 'dataSchemas'] as $key) {
      if (!isset($module[$key])) {
        throw new \InvalidArgumentException('Incomplete ActivityInfo module snapshot.');
      }
    }
    foreach (['attachmentTypes', 'metricModels', 'metrics', 'dataForms'] as $role) {
      if (!isset($module['tables'][$role]['rows']) || !is_array($module['tables'][$role]['rows'])) {
        throw new \InvalidArgumentException('Missing required ActivityInfo configuration table: ' . $role);
      }
    }
    $types = $this->rows($module, 'attachmentTypes');
    $models = $this->rows($module, 'metricModels');
    $profiles = [];
    $used = [];
    $diagnostics = $module['diagnostics'] ?? [];
    $this->checkPhysicalFields($module, $diagnostics);
    foreach (['indicators', 'caseloads', 'costs'] as $role) {
      foreach ($this->rows($module, $role) as $attachment) {
        $type_id = $attachment['ATYPE._id'] ?? '';
        $model_id = $attachment['MM._id'] ?? '';
        if (!isset($types[$type_id], $models[$model_id])) {
          $diagnostics[] = ['code' => 'unresolved_attachment_model', 'source' => $attachment['id']];
          continue;
        }
        $selection = [$type_id, $model_id, $attachment['DM._id'] ?? NULL, $attachment['PM._id'] ?? NULL];
        $key = hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
        $profiles[$key] ??= [
          'selection' => $selection,
          'attachments' => [],
          'units' => [],
          'time_methods' => [],
          'assigned' => TRUE,
        ];
        $profiles[$key]['attachments'][] = $attachment['id'];
        if (!empty($attachment['UNIT.NAME'])) {
          $profiles[$key]['units'][$attachment['UNIT.NAME']] = $attachment['UNIT.NAME'];
        }
        if (!empty($attachment['TIMECALC.REFCODE'])) {
          $profiles[$key]['time_methods'][$attachment['TIMECALC.REFCODE']] = $attachment['TIMECALC.REFCODE'];
        }
        $used[$type_id][$model_id] = TRUE;
      }
    }
    foreach ($models as $model_id => $model) {
      $restricted_types = $this->referenceIds($model, 'ATYPES');
      foreach ($types as $type_id => $type) {
        if (($model['EFORM.REFCODE'] ?? NULL) !== ($type['EFORM.REFCODE'] ?? NULL) || isset($used[$type_id][$model_id]) || ($restricted_types && !in_array($type_id, $restricted_types, TRUE))) {
          continue;
        }
        $selection = [$type_id, $model_id, NULL, NULL];
        $key = hash('sha256', json_encode($selection, JSON_THROW_ON_ERROR));
        $profiles[$key] = [
          'selection' => $selection,
          'attachments' => [],
          'units' => [],
          'time_methods' => [],
          'assigned' => FALSE,
        ];
      }
    }
    $definitions = [];
    foreach ($profiles as $key => $profile) {
      $definitions[] = $this->buildDefinition($module, $key, $profile);
    }
    usort($definitions, fn (array $a, array $b) => ($b['context']['assigned'] <=> $a['context']['assigned']) ?: strnatcasecmp($a['label'], $b['label']));
    $entities = [];
    foreach (['coordinationLevels' => 'coordination', 'logframeLevels' => 'logframe'] as $table => $role) {
      foreach ($this->rows($module, $table) as $row) {
        $entities[] = [
          'id' => $row['id'],
          'code' => $row['REFCODE'],
          'label' => $row['NAME'],
          'role' => $role,
          'order' => $row['REFLEVEL'] ?? NULL,
          'parent_codes' => $row['PARENT_LFL_REFCODES'] ?? NULL,
        ];
      }
    }
    return $this->catalogBuilder->build([
      'provider' => 'activityinfo',
      'source_id' => $module['id'],
      'label' => $module['label'],
      'version' => $module['version'],
      'fetched_at' => $fetched_at,
      'kind' => $module['kind'] ?? 'unknown',
      'inspection_only' => TRUE,
      'definitions' => $definitions,
      'entity_types' => $entities,
      'plan_links' => array_values($this->rows($module, 'planLinks')),
      'diagnostics' => $diagnostics,
    ], ['source_snapshot' => $module]);
  }

  /**
   * Builds one effective profile without assuming all attachments share it.
   */
  private function buildDefinition(array $module, string $key, array $profile): array {
    [$type_id, $model_id, $dimension_id, $period_id] = $profile['selection'];
    $type = $this->rows($module, 'attachmentTypes')[$type_id];
    $model = $this->rows($module, 'metricModels')[$model_id];
    $dimension_model = $this->rows($module, 'disaggregationModels')[$dimension_id ?? ''] ?? [];
    $period_model = $this->rows($module, 'periodModels')[$period_id ?? ''] ?? [];
    $diagnostics = [];
    if (!$profile['assigned']) {
      $diagnostics[] = ['code' => 'unassigned_model_preview', 'source' => $model['REFCODE']];
    }
    if ($profile['assigned'] && (!$dimension_model || !$period_model)) {
      $diagnostics[] = ['code' => 'unresolved_selected_models', 'source' => $model['REFCODE']];
    }
    $fields = $this->buildFields($module, $model, $diagnostics);
    $data_form_ids = [];
    foreach ($fields as $field) {
      foreach ($field['sources'] as $source) {
        $data_form_ids[$source['data_form_id']] = TRUE;
      }
    }
    $parts = [$type['REFCODE'], $model['REFCODE']];
    if ($dimension_model) {
      $parts[] = 'DM:' . $dimension_model['REFCODE'];
    }
    if ($period_model) {
      $parts[] = 'PM:' . $period_model['REFCODE'];
    }
    return [
      'id' => 'activityinfo:' . $module['id'] . ':' . $key,
      'label' => implode(' / ', $parts),
      'ref_code' => $type['REFCODE'],
      'type_label' => $type['NAME'] ?? $type['REFCODE'],
      'entity_types' => array_values(array_filter(array_unique(explode('.', ($type['CDL_REFCODES'] ?? '') . '.' . ($type['LFL_REFCODES'] ?? ''))))),
      'kind' => ['IND' => 'indicator', 'CSL' => 'caseload', 'CST' => 'cost'][$type['EFORM.REFCODE'] ?? ''] ?? 'unknown',
      'fields' => array_values($fields),
      'period_sets' => $this->buildPeriodSets($module, $period_model, $data_form_ids, $diagnostics),
      'dimensions' => $this->buildDimensions($module, $dimension_model, $data_form_ids, $diagnostics),
      'diagnostics' => $diagnostics,
      'context' => [
        'assigned' => $profile['assigned'],
        'attachment_ids' => $profile['attachments'],
        'unit_labels' => array_values($profile['units']),
        'time_methods' => array_values($profile['time_methods']),
        'metric_model' => $model['REFCODE'],
        'disaggregation_model' => $dimension_model['REFCODE'] ?? NULL,
        'period_model' => $period_model['REFCODE'] ?? NULL,
        'entity_codes' => [
          'coordination' => $type['CDL_REFCODES'] ?? NULL,
          'logframe' => $type['LFL_REFCODES'] ?? NULL,
        ],
      ],
    ];
  }

  /**
   * Resolves V1 reference membership and V2 final-value code membership.
   */
  private function buildFields(array $module, array $model, array &$diagnostics): array {
    $manual = array_merge($this->referenceIds($model, 'METRICS_MAN'), $this->referenceIds($model, 'METRICS_MAND'), $this->referenceIds($model, 'METRICS_OPT'));
    $allowed = array_merge($manual, $this->referenceIds($model, 'METRICS_CALC'));
    $codes = $this->codeSet($model['METRIC_CCODES_CALCRLV'] ?? '');
    $has_code_membership = array_key_exists('METRIC_CCODES_CALCRLV', $model);
    $manual_codes = $this->codeSet($model['METRIC_CCODES_MANRLV'] ?? '');
    $data_forms = $this->rows($module, 'dataForms');
    $fields = [];
    foreach ($this->rows($module, 'metrics') as $row) {
      if ($has_code_membership ? !in_array($row['CCODE'] ?? '', $codes, TRUE) : !in_array($row['id'], $allowed, TRUE)) {
        continue;
      }
      $form = $data_forms[$row['DFORM._id'] ?? ''] ?? NULL;
      $phase = ['PLAN' => 'planning', 'MNTR' => 'monitoring', 'NEED' => 'needs'][$form['PROCESS.REFCODE'] ?? ''] ?? NULL;
      if (!$form || !$phase) {
        $diagnostics[] = ['code' => 'unresolved_field_process', 'source' => $row['CCODE'] ?? $row['id']];
        continue;
      }
      $scope = $this->getScope($form);
      if ($scope === 'unknown') {
        $diagnostics[] = ['code' => 'unknown_form_scope', 'source' => $form['REFCODE']];
      }
      $metric_code = $row['GLOBMETRIC.REFCODE'] ?? preg_replace('/^AMOUNT_/', '', $row['REFCODE']);
      $role = self::ROLES[$metric_code] ?? 'source_' . strtolower($metric_code);
      $field_key = ($scope === 'coordination' ? '' : $scope . '.') . $phase . '.' . $role;
      $schema = $module['dataSchemas'][$form['REFCODE']] ?? [];
      $physical = array_column($schema['fields'] ?? [], NULL, 'code')[$row['REFCODE']] ?? NULL;
      $unit_label = $row['UNIT_FXD.NAME'] ?? $row['GLOBMETRIC.GLOBUNIT.NAME'] ?? NULL;
      $unit = [
        'mode' => ($row['UNITSRC'] ?? NULL) === 'Attachment' ? 'attachment' : ($unit_label ? 'fixed' : 'unknown'),
        'label' => $unit_label,
      ];
      $raw_type = strtolower((string) ($row['DATAENTRY'] ?? $row['GLOBMETRIC.DATATYPE'] ?? ''));
      $data_type = in_array($raw_type, ['number', 'numeric', 'quantity'], TRUE) ? 'number' : ($raw_type ?: 'unverified');
      $available = $physical !== NULL;
      if (!$available) {
        $diagnostics[] = ['code' => 'missing_physical_metric', 'source' => $form['REFCODE'] . '.' . $row['REFCODE']];
      }
      if (isset($fields[$field_key]) && ($fields[$field_key]['unit'] !== $unit || $fields[$field_key]['data_type'] !== $data_type)) {
        $diagnostics[] = ['code' => 'incompatible_field_variants', 'source' => $row['CCODE']];
        $field_key .= '.' . $form['REFCODE'];
      }
      $temporal_kind = match ($phase) {
        'planning' => 'static',
        'needs' => 'snapshot',
        default => in_array($metric_code, ['CME', 'CRE', 'PCM', 'PCR'], TRUE) ? 'cumulative' : 'periodic',
      };
      $fields[$field_key] ??= [
        'key' => $field_key,
        'role' => $role,
        'phase' => $phase,
        'scope' => $scope,
        'label' => ($row['NAME'] ?? NULL) ?: $metric_code,
        'data_type' => $data_type,
        'unit' => $unit,
        'temporal_kind' => $temporal_kind,
        'available' => FALSE,
        'sources' => [],
        'aliases' => [],
      ];
      $fields[$field_key]['available'] = $fields[$field_key]['available'] || $available;
      $fields[$field_key]['sources'][] = [
        'code' => $form['REFCODE'] . '.' . $metric_code,
        'data_form_id' => $form['id'],
        'data_form' => $form['REFCODE'],
        'data_level' => $form['DATALEVEL.REFCODE'] ?? NULL,
        'form_id' => $schema['id'] ?? NULL,
        'field_id' => $physical['id'] ?? NULL,
        'field_code' => $row['REFCODE'],
        'available' => $available,
        'manual' => in_array($row['id'], $manual, TRUE) || in_array($row['CCODE'] ?? '', $manual_codes, TRUE),
      ];
    }
    $known_metrics = $this->rows($module, 'metrics');
    foreach (array_diff($allowed, array_keys($known_metrics)) as $missing) {
      $diagnostics[] = ['code' => 'unresolved_metric_membership', 'source' => $missing];
    }
    foreach (array_diff($codes, array_column($known_metrics, 'CCODE')) as $missing) {
      $diagnostics[] = ['code' => 'unresolved_metric_membership', 'source' => $missing];
    }
    ksort($fields);
    return $fields;
  }

  /**
   * Builds data-form-specific schedules from typed source references.
   */
  private function buildPeriodSets(array $module, array $model, array $used_forms, array &$diagnostics): array {
    $sets = [];
    foreach ($this->rows($module, 'dataForms') as $form_id => $form) {
      if (!isset($used_forms[$form_id]) || ($form['PROCESS.REFCODE'] ?? '') === 'PLAN' || !$model) {
        continue;
      }
      $groups = [];
      $period_ids = [];
      if (array_key_exists('GNUM', $model)) {
        foreach (['G1', 'G2'] as $group) {
          if (in_array($form_id, $this->referenceIds($model, $group . '_DFORMS'), TRUE)) {
            $groups = array_merge($groups, $this->referenceCodes($module, $model['references'][$group . '_PGROUPS'] ?? [], $diagnostics));
          }
        }
      }
      else {
        $partner = $this->getScope($form) === 'partner' && ($model['USELP'] ?? 'Same') !== 'Same';
        $suffix = $partner ? 'LP' : 'LC';
        if (($model['USEPGROUP'] ?? '') === 'Grouped') {
          $groups = $this->referenceCodes($module, $model['references']['PGROUPS_' . $suffix] ?? [], $diagnostics);
        }
        else {
          $period_ids = $this->referenceIds($model, 'PERIODS_' . $suffix);
        }
      }
      foreach ($this->rows($module, 'periods') as $period) {
        if ($period_ids && (in_array($period['id'], $period_ids, TRUE) || in_array($period['GLOBPERIOD._id'] ?? '', $period_ids, TRUE))) {
          $groups[] = $period['GLOBPERIOD.GLOBPGROUP.REFCODE'];
        }
      }
      foreach (array_unique($groups) as $group_code) {
        $members = [];
        foreach ($this->rows($module, 'periods') as $period) {
          if (($period['GLOBPERIOD.GLOBPGROUP.REFCODE'] ?? NULL) !== $group_code || ($period_ids && !in_array($period['id'], $period_ids, TRUE) && !in_array($period['GLOBPERIOD._id'] ?? '', $period_ids, TRUE))) {
            continue;
          }
          $kind = match ($period['GLOBPERIOD.GLOBPGROUP.PERIODTYPE'] ?? '') {
            'Moment' => 'as_of',
            'Period' => 'interval',
            default => 'unknown',
          };
          if ($kind === 'unknown') {
            $diagnostics[] = ['code' => 'unknown_period_kind', 'source' => $period['REFCODE']];
          }
          $members[] = [
            'id' => $period['id'],
            'code' => $period['REFCODE'],
            'kind' => $kind,
            'start' => $period['GLOBPERIOD.STARTDATE'] ?? NULL,
            'end' => $period['GLOBPERIOD.ENDDATE'] ?? NULL,
          ];
        }
        usort($members, fn (array $a, array $b) => [$a['end'], $a['code']] <=> [$b['end'], $b['code']]);
        $sets[] = [
          'data_form' => $form['REFCODE'],
          'scope' => $this->getScope($form),
          'group' => $group_code,
          'periods' => $members,
        ];
        if (!$members) {
          $diagnostics[] = ['code' => 'empty_period_set', 'source' => $form['REFCODE'] . ':' . $group_code];
        }
      }
    }
    return $sets;
  }

  /**
   * Resolves dimension membership without aliasing mismatching physical fields.
   */
  private function buildDimensions(array $module, array $model, array $used_forms, array &$diagnostics): array {
    $codes = $this->codeSet($model['DISAG_CCODES_RLV'] ?? '');
    $has_code_membership = array_key_exists('DISAG_CCODES_RLV', $model);
    $references = array_merge($this->referenceIds($model, 'RFORMS_OPT'), $this->referenceIds($model, 'RFORMS_MAND'));
    $configs = array_merge($this->referenceIds($model, 'DISAGCONFIGS_OPT'), $this->referenceIds($model, 'DISAGS_OPT'), $this->referenceIds($model, 'DISAGS_MAND'));
    $forms = $this->rows($module, 'dataForms');
    $reference_forms = $this->rows($module, 'referenceForms');
    $dimensions = [];
    foreach ($this->rows($module, 'dimensions') as $row) {
      $form_id = $row['DFORM._id'] ?? '';
      $reference_id = $row['RFORM._id'] ?? '';
      $selected = $has_code_membership ? in_array($row['CCODE'] ?? '', $codes, TRUE) : (($model['USE'] ?? '') === 'All' ? in_array($reference_id, $references, TRUE) : in_array($row['id'], $configs, TRUE));
      if (!isset($used_forms[$form_id], $forms[$form_id]) || !$selected) {
        continue;
      }
      $form = $forms[$form_id];
      $physical = array_column($module['dataSchemas'][$form['REFCODE']]['fields'] ?? [], NULL, 'code')[$row['REFCODE']] ?? NULL;
      $dimensions[] = [
        'data_form' => $form['REFCODE'],
        'scope' => $this->getScope($form),
        'field_code' => $row['REFCODE'],
        'label' => $row['NAME'] ?? $row['REFCODE'],
        'reference_code' => $reference_forms[$reference_id]['REFCODE'] ?? NULL,
        'components' => $reference_forms[$reference_id]['RDIMS.REFCODE'] ?? NULL,
        'available' => $physical !== NULL,
      ];
      if (!$physical) {
        $diagnostics[] = ['code' => 'missing_physical_dimension', 'source' => $form['REFCODE'] . '.' . $row['REFCODE']];
      }
    }
    return $dimensions;
  }

  /**
   * Checks unused template fields too, without making them effective members.
   */
  private function checkPhysicalFields(array $module, array &$diagnostics): void {
    $forms = $this->rows($module, 'dataForms');
    foreach (['metrics', 'dimensions'] as $role) {
      foreach ($this->rows($module, $role) as $row) {
        $form = $forms[$row['DFORM._id'] ?? ''] ?? NULL;
        $schema = $module['dataSchemas'][$form['REFCODE'] ?? ''] ?? [];
        $fields = array_column($schema['fields'] ?? [], NULL, 'code');
        if (!isset($fields[$row['REFCODE']])) {
          $diagnostics[] = [
            'code' => 'configured_' . ($role === 'metrics' ? 'metric' : 'dimension') . '_missing',
            'source' => ($form['REFCODE'] ?? $row['DFORM._id'] ?? '?') . '.' . $row['REFCODE'],
          ];
        }
      }
    }
  }

  /**
   * V1 identifies partner forms by user level; V2 also supplies EFORM_LP.
   */
  private function getScope(array $form): string {
    if (!empty($form['EFORM_LP.REFCODE']) || ($form['USERLEVEL.REFCODE'] ?? '') === 'LP') {
      return 'partner';
    }
    return ($form['USERLEVEL.REFCODE'] ?? '') === 'LC' ? 'coordination' : 'unknown';
  }

  /**
   * Returns source rows indexed by record ID and rejects ambiguous identities.
   */
  private function rows(array $module, string $role): array {
    $rows = $module['tables'][$role]['rows'] ?? [];
    $indexed = array_column($rows, NULL, 'id');
    if (count($indexed) !== count($rows)) {
      throw new \InvalidArgumentException('Duplicate or missing source record ID in ' . $role);
    }
    return $indexed;
  }

  /**
   * Returns record IDs from typed ActivityInfo reference arrays.
   */
  private function referenceIds(array $row, string $field): array {
    return array_column($row['references'][$field] ?? [], 'recordId');
  }

  /**
   * Resolves source reference codes without parsing human-readable lists.
   */
  private function referenceCodes(array $module, array $references, array &$diagnostics): array {
    $codes = [];
    foreach ($references as $reference) {
      $rows = array_column($module['referenceCodes'][$reference['formId']] ?? [], NULL, 'id');
      if (isset($rows[$reference['recordId']]['code'])) {
        $codes[] = $rows[$reference['recordId']]['code'];
      }
      else {
        $diagnostics[] = [
          'code' => 'unresolved_period_reference',
          'source' => $reference['formId'] . ':' . $reference['recordId'],
        ];
      }
    }
    return $codes;
  }

  /**
   * Decodes the source's explicit pipe-delimited membership-code protocol.
   */
  private function codeSet(string $value): array {
    return array_values(array_filter(explode('|', $value), static fn (string $code) => $code !== ''));
  }

}
