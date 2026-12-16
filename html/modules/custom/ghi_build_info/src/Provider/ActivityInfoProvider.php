<?php

namespace Drupal\ghi_build_info\Provider;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_build_info\ActivityInfo\SnapshotCompiler;
use Drupal\ghi_build_info\ActivityInfo\SnapshotRepository;
use Drupal\ghi_build_info\BuildInfoProviderInterface;
use Drupal\ghi_build_info\Definition\BuildInfoCatalog;

/**
 * Adapts cached ActivityInfo snapshots for metadata-only testing.
 */
final class ActivityInfoProvider implements BuildInfoProviderInterface {

  /**
   * Constructs the source provider.
   */
  public function __construct(private readonly SnapshotRepository $snapshots, private readonly SnapshotCompiler $compiler) {}

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return 'activityinfo';
  }

  /**
   * {@inheritdoc}
   */
  public function label(): TranslatableMarkup {
    return new TranslatableMarkup('ActivityInfo snapshots');
  }

  /**
   * {@inheritdoc}
   */
  public function getSources(): array {
    return $this->snapshots->getSources();
  }

  /**
   * {@inheritdoc}
   */
  public function getCatalog(string $source_id): ?BuildInfoCatalog {
    $snapshot = $this->snapshots->get($source_id);
    return $snapshot ? $this->compiler->compile($snapshot['module'], $snapshot['fetched_at']) : NULL;
  }

}
