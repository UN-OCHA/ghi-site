<?php

namespace Drupal\ghi_build_info\Drush\Commands;

use Drupal\ghi_build_info\ActivityInfo\SnapshotRepository;
use Drupal\ghi_build_info\BuildInfoManager;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Loads private snapshots and exposes shared metadata for adapter development.
 */
final class BuildInfoCommands extends DrushCommands {

  private const SHOW_OPTIONS = [
    'definition' => NULL,
    'include-debug' => FALSE,
  ];

  /**
   * Constructs the command handler.
   */
  public function __construct(private readonly SnapshotRepository $snapshots, private readonly BuildInfoManager $manager) {
    parent::__construct();
  }

  /**
   * Creates the command handler from the Drupal container.
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('ghi_build_info.snapshots'), $container->get('ghi_build_info.manager'));
  }

  /**
   * Loads sanitized source snapshots into the permanent response cache.
   */
  #[CLI\Command(name: 'ghi-build-info:load')]
  #[CLI\Argument(name: 'file', description: 'Private JSON file produced by the ActivityInfo metadata exporter.')]
  public function load(string $file): void {
    if (!is_file($file) || !is_readable($file) || filesize($file) > 20 * 1024 * 1024) {
      throw new \InvalidArgumentException('A readable snapshot file of at most 20 MiB is required.');
    }
    $snapshot = json_decode(file_get_contents($file), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($snapshot)) {
      throw new \InvalidArgumentException('A JSON snapshot object is required.');
    }
    $sources = $this->snapshots->store($snapshot);
    $this->logger()->success(dt('Cached @count ActivityInfo metadata sources. No entities or public data were changed.', ['@count' => count($sources)]));
  }

  /**
   * Lists cached source identifiers.
   */
  #[CLI\Command(name: 'ghi-build-info:sources')]
  public function sources(): void {
    $this->output()->writeln(json_encode($this->snapshots->getSources(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
  }

  /**
   * Prints the shared catalog or one selected definition.
   */
  #[CLI\Command(name: 'ghi-build-info:show')]
  #[CLI\Argument(name: 'provider', description: 'Explicit provider: activityinfo or legacy.')]
  #[CLI\Argument(name: 'source', description: 'ActivityInfo database ID or legacy Fabric plan ID.')]
  #[CLI\Option(name: 'definition', description: 'Print only this source-scoped definition ID.')]
  #[CLI\Option(name: 'include-debug', description: 'Include source-specific profiles, mappings and diagnostic evidence.')]
  public function show(string $provider, string $source, array $options = self::SHOW_OPTIONS): void {
    $catalog = $this->manager->getCatalog($provider, $source);
    if (!$catalog) {
      throw new \InvalidArgumentException('Build information is unavailable for that source.');
    }
    $data = $catalog->toArray();
    if ($options['definition']) {
      $definition = $catalog->getDefinition($options['definition']);
      if (!$definition) {
        throw new \InvalidArgumentException('The selected definition is unavailable.');
      }
      $data = $definition->toArray();
      $data['contexts'] = $catalog->getContexts($definition->id());
    }
    if ($options['include-debug']) {
      $data['debug'] = $catalog->getDebugInfo($options['definition']);
    }
    $this->output()->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
  }

}
