<?php

namespace Drupal\ghi_build_info;

use Drupal\ghi_build_info\Definition\BuildInfoCatalog;

/**
 * Resolves explicit providers and memoizes catalogs for one request.
 */
final class BuildInfoManager {

  /**
   * The registered providers.
   *
   * @var \Drupal\ghi_build_info\BuildInfoProviderInterface[]
   */
  private array $providers = [];

  /**
   * Request-local catalogs; source response snapshots are cached separately.
   *
   * @var array<string, \Drupal\ghi_build_info\Definition\BuildInfoCatalog|null>
   */
  private array $catalogs = [];

  /**
   * Registers a tagged metadata provider.
   */
  public function addProvider(BuildInfoProviderInterface $provider): void {
    $id = $provider->getId();
    if (isset($this->providers[$id])) {
      throw new \InvalidArgumentException('Duplicate build-information provider.');
    }
    $this->providers[$id] = $provider;
  }

  /**
   * Returns translated provider labels.
   */
  public function getProviderOptions(): array {
    return array_map(fn (BuildInfoProviderInterface $provider) => $provider->label(), $this->providers);
  }

  /**
   * Returns discoverable sources for a provider.
   */
  public function getSources(string $provider_id): array {
    return $this->getProvider($provider_id)->getSources();
  }

  /**
   * Returns a catalog without guessing or falling back to another provider.
   */
  public function getCatalog(string $provider_id, string $source_id): ?BuildInfoCatalog {
    $key = json_encode([$provider_id, $source_id], JSON_THROW_ON_ERROR);
    if (!array_key_exists($key, $this->catalogs)) {
      $this->catalogs[$key] = $this->getProvider($provider_id)->getCatalog($source_id);
    }
    return $this->catalogs[$key];
  }

  /**
   * Returns the registered provider or rejects an unknown identifier.
   */
  private function getProvider(string $id): BuildInfoProviderInterface {
    return $this->providers[$id] ?? throw new \InvalidArgumentException('Unknown build-information provider.');
  }

}
