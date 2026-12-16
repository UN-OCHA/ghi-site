<?php

namespace Drupal\ghi_build_info\Provider;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_build_info\BuildInfoProviderInterface;
use Drupal\ghi_build_info\CatalogBuilder;
use Drupal\ghi_build_info\Definition\BuildInfoCatalog;
use Drupal\ghi_plans\ApiObjects\Prototypes\AttachmentPrototype;
use Drupal\hpc_api\Query\FabricQueryManager;

/**
 * Adapts prototypes after the established corrections have been applied.
 */
final class LegacyPrototypeProvider implements BuildInfoProviderInterface {

  /**
   * Constructs the legacy provider.
   */
  public function __construct(private readonly FabricQueryManager $queries, private readonly CatalogBuilder $catalogBuilder = new CatalogBuilder()) {}

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'legacy';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return new TranslatableMarkup('Legacy Fabric prototypes');
  }

  /**
   * {@inheritdoc}
   */
  public function getSources(): array {
    // Discovery is an explicit plan ID, not a site-wide remote inventory query.
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCatalog(string $source_id): ?BuildInfoCatalog {
    if (!ctype_digit($source_id) || (int) $source_id <= 0 || (string) (int) $source_id !== $source_id) {
      throw new \InvalidArgumentException('A positive Fabric plan ID is required.');
    }
    $prototypes = $this->queries->createInstance('attachment_prototype')->getDataPrototypesForPlan((int) $source_id, TRUE);
    if (!$prototypes) {
      return NULL;
    }
    $definitions = array_map(fn (AttachmentPrototype $prototype) => $this->normalizePrototype($prototype), $prototypes);
    $entities = [];
    $plan = $this->queries->createInstance('entity_prototype')->getPlanPrototype((int) $source_id);
    foreach ($plan?->getEntityPrototypes() ?? [] as $prototype) {
      $entities[] = [
        'id' => (string) $prototype->id(),
        'code' => $prototype->getRefCode(),
        'label' => $prototype->getNameSingular(),
        'role' => $prototype->isGoverningEntity() ? 'coordination' : 'logframe',
        'order' => $prototype->getOrderNumber(),
        'parent_codes' => NULL,
      ];
    }
    return $this->catalogBuilder->build([
      'provider' => 'legacy',
      'source_id' => $source_id,
      'label' => $source_id,
      'version' => hash('sha256', json_encode($definitions, JSON_THROW_ON_ERROR)),
      'fetched_at' => NULL,
      'kind' => 'legacy',
      'inspection_only' => FALSE,
      'definitions' => array_values($definitions),
      'entity_types' => $entities,
      'plan_links' => [],
      'diagnostics' => [],
    ]);
  }

  /**
   * Normalizes corrected legacy fields while preserving their original indexes.
   */
  public function normalizePrototype(AttachmentPrototype $prototype): array {
    $fields = [];
    $counts = array_count_values(array_filter(array_column($prototype->getFieldDefinitions(), 'metric_type')));
    foreach ($prototype->getFieldDefinitions() as $index => $definition) {
      $role = $definition['metric_type'];
      if (!$role) {
        continue;
      }
      $source_role = $definition['source'] ?? $role;
      $phase = array_key_exists($role, $prototype->getMeasurementFields()) || array_key_exists($source_role, $prototype->getMeasurementFields()) ? 'monitoring' : (array_key_exists($role, $prototype->getPlanningFields()) || array_key_exists($source_role, $prototype->getPlanningFields()) ? 'planning' : 'unknown');
      $field_key = $phase . '.' . $role . (($counts[$role] ?? 0) > 1 ? '.legacy_' . $index : '');
      $fields[] = [
        'key' => $field_key,
        'role' => $role,
        'phase' => $phase,
        'scope' => 'unknown',
        'label' => $definition['label'] ?? $role,
        'data_type' => 'number',
        'unit' => ['mode' => 'unknown', 'label' => NULL],
        'temporal_kind' => $phase === 'planning' ? 'static' : 'legacy',
        'available' => TRUE,
        'legacy_index' => (int) $index,
        'legacy_definition' => $definition,
        'aliases' => [$role],
        'sources' => [
          [
            'code' => $role,
            'field_code' => $definition['raw_type'],
            'data_form' => 'legacy',
            'available' => TRUE,
          ],
        ],
      ];
    }
    return [
      'id' => 'legacy:' . $prototype->getPlanId() . ':' . $prototype->id(),
      'label' => $prototype->getName(),
      'type_label' => $prototype->getName(),
      'ref_code' => $prototype->getRefCode(),
      'entity_types' => $prototype->getEntityRefCodes(),
      'kind' => $prototype->getType(),
      'fields' => $fields,
      'period_sets' => [],
      'dimensions' => [],
      'diagnostics' => [],
      'context' => [
        'legacy_prototype_id' => $prototype->id(),
        'entity_codes' => $prototype->getEntityRefCodes(),
        'time_methods' => $prototype->getCalculationMethods(),
        'unknown_capabilities' => ['period_models', 'dimension_models'],
      ],
    ];
  }

}
