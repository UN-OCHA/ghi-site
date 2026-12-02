<?php

namespace Drupal\ghi_gho;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;

/**
 * Keeps year overviews and listings within the administration interface.
 */
class GhoYearRouteProvider extends AdminHtmlRouteProvider {

  /**
   * {@inheritdoc}
   */
  protected function getCanonicalRoute(EntityTypeInterface $entity_type) {
    $route = parent::getCanonicalRoute($entity_type);
    $route?->setOption('_admin_route', TRUE);
    $route?->setDefault('_title_callback', '\Drupal\ghi_gho\Controller\GhoYearController::title');
    return $route;
  }

  /**
   * {@inheritdoc}
   */
  protected function getCollectionRoute(EntityTypeInterface $entity_type) {
    $route = parent::getCollectionRoute($entity_type);
    $route?->setOption('_admin_route', TRUE);
    return $route;
  }

}
