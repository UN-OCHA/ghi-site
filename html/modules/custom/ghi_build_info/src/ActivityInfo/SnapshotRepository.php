<?php

namespace Drupal\ghi_build_info\ActivityInfo;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;

/**
 * Stores manually refreshed source snapshots in the existing permanent bin.
 */
final class SnapshotRepository {

  private const INVENTORY_CID = 'ghi_build_info:activityinfo:inventory';

  /**
   * Constructs the snapshot repository.
   */
  public function __construct(private readonly CacheBackendInterface $cache, private readonly SnapshotCompiler $compiler) {}

  /**
   * Validates all modules before replacing cached inspection snapshots.
   *
   * @param array $snapshot
   *   A sanitized exporter snapshot, not an arbitrary API response.
   *
   * @return array
   *   Imported source labels keyed by database ID.
   */
  public function store(array $snapshot): array {
    if (($snapshot['format'] ?? NULL) !== 'ha-activityinfo-build-info-snapshot' || ($snapshot['version'] ?? NULL) !== 1 || empty($snapshot['fetchedAt']) || !is_string($snapshot['fetchedAt']) || empty($snapshot['modules']) || !is_array($snapshot['modules'])) {
      throw new \InvalidArgumentException('Unsupported ActivityInfo build-information snapshot.');
    }
    $sources = [];
    foreach ($snapshot['modules'] as $module) {
      if (!is_array($module) || empty($module['id']) || !is_string($module['id']) || isset($sources[$module['id']])) {
        throw new \InvalidArgumentException('Missing or duplicate ActivityInfo database ID.');
      }
      $this->compiler->compile($module, $snapshot['fetchedAt']);
      $sources[$module['id']] = ['label' => $module['label'], 'kind' => $module['kind'] ?? 'unknown'];
    }
    foreach ($snapshot['modules'] as $module) {
      $data = ['module' => $module, 'fetched_at' => $snapshot['fetchedAt']];
      $this->cache->set($this->cid($module['id']), $data, Cache::PERMANENT, ['ghi_build_info:activityinfo']);
    }
    $this->cache->set(self::INVENTORY_CID, $sources, Cache::PERMANENT, ['ghi_build_info:activityinfo']);
    return array_map(fn (array $source) => $source['label'], $sources);
  }

  /**
   * Returns cached sources, with live modules before templates.
   */
  public function getSources(): array {
    $sources = $this->cache->get(self::INVENTORY_CID)?->data ?? [];
    uasort($sources, fn (array $a, array $b) => [
      $a['kind'] === 'template', $a['label'],
    ] <=> [$b['kind'] === 'template', $b['label']]);
    return array_map(fn (array $source) => $source['label'], $sources);
  }

  /**
   * Returns a cached source response, not a persisted normalized object graph.
   */
  public function get(string $source_id): ?array {
    if (!array_key_exists($source_id, $this->getSources())) {
      return NULL;
    }
    return $this->cache->get($this->cid($source_id))?->data ?? NULL;
  }

  /**
   * Returns a namespaced cache ID for an opaque source identifier.
   */
  private function cid(string $source_id): string {
    return 'ghi_build_info:activityinfo:' . hash('sha256', $source_id);
  }

}
