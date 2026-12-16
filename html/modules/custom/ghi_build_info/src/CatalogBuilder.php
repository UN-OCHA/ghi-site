<?php

namespace Drupal\ghi_build_info;

use Drupal\ghi_build_info\Definition\BuildInfoCatalog;

/**
 * Separates reusable HA field sets from attachment-specific capabilities.
 */
final class CatalogBuilder {

  private const FIELD_PROPERTIES = [
    'key', 'role', 'phase', 'scope', 'label', 'data_type', 'unit',
    'temporal_kind', 'available',
  ];

  /**
   * Projects adapter internals into a small, source-neutral catalog.
   *
   * @param array $source
   *   Adapter profiles, including internal source bindings.
   * @param array $debug
   *   Protected evidence, excluded from the public projection.
   *
   * @return \Drupal\ghi_build_info\Definition\BuildInfoCatalog
   *   Shared fields, separate contexts/calendars and opt-in debug evidence.
   */
  public function build(array $source, array $debug = []): BuildInfoCatalog {
    $definitions = [];
    $contexts = [];
    $calendars = [];
    $identifiers = [];
    $definition_sources = [];
    $context_sources = [];
    $entities = array_column($source['entity_types'] ?? [], 'label', 'code');
    foreach ($source['definitions'] as $profile) {
      $fields = [];
      $aliases = [];
      foreach ($profile['fields'] as $field) {
        $fields[$field['key']] = array_intersect_key($field, array_flip(self::FIELD_PROPERTIES));
        foreach ($field['aliases'] ?? [] as $alias) {
          $aliases[$alias][] = $field['key'];
        }
        if (isset($field['legacy_index'])) {
          $aliases[(string) $field['legacy_index']][] = $field['key'];
        }
      }
      ksort($fields);
      ksort($aliases);
      $applicability = [];
      foreach ($profile['entity_types'] ?? [] as $code) {
        $applicability[$code] = $entities[$code] ?? $code;
      }
      ksort($applicability);
      $definition = [
        'type_key' => $profile['ref_code'],
        'kind' => $profile['kind'],
        'entity_types' => $applicability,
        'fields' => array_values($fields),
      ];
      // Calendar, breakdown and model identities do not define a field set.
      $id = $source['provider'] . ':' . $source['source_id'] . ':fields:' . $this->hash([$definition, $aliases]);
      $definitions[$id] ??= ['id' => $id, 'label' => $profile['type_label'] ?? $profile['label']] + $definition;
      $identifiers[$id] = $aliases;
      $definition_sources[$id][] = $profile['id'];
      $field_calendars = [];
      foreach ($profile['fields'] as $field) {
        $keys = [];
        foreach ($profile['period_sets'] as $set) {
          if (!in_array($set['data_form'], array_column($field['sources'], 'data_form'), TRUE)) {
            continue;
          }
          $calendar = [
            'frequency' => match ($set['group']) {
              'M' => 'monthly',
              'Q' => 'quarterly',
              'Y' => 'yearly',
              'EM' => 'month_end',
              default => 'other',
            },
            'periods' => $set['periods'],
          ];
          $calendar_id = 'calendar:' . $this->hash([$calendar, $set['group']]);
          $calendars[$calendar_id] = ['id' => $calendar_id] + $calendar;
          $keys[$calendar_id] = $calendar_id;
        }
        ksort($keys);
        // Unknown is not an empty calendar, and static fields need no calendar.
        $field_calendars[$field['key']] = $keys ? array_values($keys) : ($field['phase'] === 'planning' ? [] : NULL);
      }
      ksort($field_calendars);
      $breakdowns = $this->buildBreakdowns($profile);
      $capabilities = [
        'definition_id' => $id,
        'field_calendars' => $field_calendars,
        'breakdowns' => $breakdowns,
      ];
      // Equal field lists do not prove that source reads are equivalent.
      $context_id = 'context:' . $this->hash([
        $capabilities, array_column($profile['fields'], 'sources', 'key'),
        $profile['period_sets'], $profile['dimensions'],
      ]);
      $contexts[$context_id] ??= ['id' => $context_id, 'attachment_ids' => [], 'assigned' => FALSE] + $capabilities;
      $contexts[$context_id]['assigned'] = $contexts[$context_id]['assigned'] || ($profile['context']['assigned'] ?? TRUE);
      $contexts[$context_id]['attachment_ids'] = array_values(array_unique(array_merge(
        $contexts[$context_id]['attachment_ids'],
        $profile['context']['attachment_ids'] ?? [],
      )));
      sort($contexts[$context_id]['attachment_ids']);
      $context_sources[$context_id][] = $profile['id'];
    }
    $assigned = [];
    foreach ($contexts as $context) {
      $assigned[$context['definition_id']] = ($assigned[$context['definition_id']] ?? FALSE) || $context['assigned'];
    }
    uasort($definitions, fn (array $a, array $b) => ($assigned[$b['id']] <=> $assigned[$a['id']]) ?: ([
      $a['label'], $a['id'],
    ] <=> [$b['label'], $b['id']]));
    uasort($contexts, fn (array $a, array $b) => ($b['assigned'] <=> $a['assigned']) ?: ($a['id'] <=> $b['id']));
    ksort($calendars);
    $metadata = array_intersect_key($source, array_flip([
      'provider', 'source_id', 'label', 'version', 'fetched_at', 'kind', 'inspection_only',
    ]));
    $metadata['definitions'] = array_values($definitions);
    $metadata['contexts'] = $contexts;
    $metadata['calendars'] = $calendars;
    $debug['source_catalog'] = $source;
    $debug['definition_sources'] = $definition_sources;
    $debug['context_sources'] = $context_sources;
    return new BuildInfoCatalog($metadata, $debug, $identifiers);
  }

  /**
   * Keeps only resolved breakdown capabilities and their applicable fields.
   */
  private function buildBreakdowns(array $profile): ?array {
    if (($profile['context']['disaggregation_model'] ?? '') === '') {
      return NULL;
    }
    $breakdowns = [];
    foreach ($profile['dimensions'] as $dimension) {
      $field_keys = [];
      foreach ($profile['fields'] as $field) {
        if (in_array($dimension['data_form'], array_column($field['sources'], 'data_form'), TRUE)) {
          $field_keys[] = $field['key'];
        }
      }
      sort($field_keys);
      $item = [
        'label' => $dimension['label'],
        'available' => $dimension['available'],
      ];
      $key = 'breakdown:' . $this->hash([
        $item, $dimension['reference_code'], $dimension['components'], $dimension['scope'],
      ]);
      $breakdowns[$key] ??= ['id' => $key] + $item + ['field_keys' => []];
      $breakdowns[$key]['field_keys'] = array_values(array_unique(array_merge($breakdowns[$key]['field_keys'], $field_keys)));
      sort($breakdowns[$key]['field_keys']);
    }
    ksort($breakdowns);
    return array_values($breakdowns);
  }

  /**
   * Returns a deterministic inspection identity, not a production logical key.
   */
  private function hash(array $value): string {
    return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
  }

}
