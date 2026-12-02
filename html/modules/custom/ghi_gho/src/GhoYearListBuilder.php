<?php

namespace Drupal\ghi_gho;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists publication decisions and their explicit transition actions.
 */
class GhoYearListBuilder extends EntityListBuilder {

  /**
   * Constructs the year listing.
   */
  public function __construct(EntityTypeInterface $entity_type, EntityStorageInterface $storage, protected DateFormatterInterface $dateFormatter) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static($entity_type, $container->get('entity_type.manager')->getStorage($entity_type->id()), $container->get('date.formatter'));
  }

  /**
   * {@inheritdoc}
   */
  protected $limit = FALSE;

  /**
   * {@inheritdoc}
   */
  public function load() {
    $years = $this->storage->loadByProperties();
    krsort($years, SORT_NUMERIC);
    return $years;
  }

  /**
   * {@inheritdoc}
   */
  public function render() {
    $build = parent::render();
    $build['#attached']['library'][] = 'ghi_gho/admin';
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader() {
    return [
      'year' => $this->t('Year'),
      'status' => $this->t('Publication status'),
      'changed' => $this->t('Last changed'),
      'author' => $this->t('Changed by'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity) {
    return [
      'year' => $entity->toLink(),
      'status' => $entity->isPublished() ? $this->t('Published', [], ['context' => 'GHO publication']) : $this->t('Draft'),
      'changed' => $this->dateFormatter->format($entity->getRevisionCreationTime(), 'short'),
      'author' => $entity->getRevisionUser()?->getDisplayName() ?? $this->t('Unknown'),
    ] + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   */
  public function getDefaultOperations(EntityInterface $entity) {
    $operations = parent::getDefaultOperations($entity);
    if (isset($operations['view'])) {
      $operations['view']['weight'] = -10;
    }
    // Keep GHO publication separate from the site's Publish → Display override.
    $operations['publication'] = [
      'title' => $entity->isPublished() ? $this->t('Unpublish', [], ['context' => 'GHO publication']) : $this->t('Publish', [], ['context' => 'GHO publication']),
      'weight' => 0,
      'url' => Url::fromRoute($entity->isPublished() ? 'entity.gho_year.unpublish' : 'entity.gho_year.publish', ['gho_year' => $entity->id()]),
      'attributes' => [
        'class' => ['use-ajax'],
        'data-dialog-type' => 'modal',
        'data-dialog-options' => Json::encode(['width' => 640]),
      ],
    ];
    $operations['history'] = [
      'title' => $this->t('Revisions'),
      'weight' => 20,
      'url' => $entity->toUrl('version-history'),
    ];
    return $operations;
  }

}
