<?php

namespace Drupal\Tests\hpc_api\Unit;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Cache\MemoryCache\MemoryCache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;

/**
 * Provides a minimal container for unit tests using Drupal's static APIs.
 *
 * Call parent::setUp() before using Drupal services. Build replacement
 * containers with ::createContainer() to retain the shared services.
 */
abstract class ContainerUnitTestBase extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    \Drupal::setContainer($this->createContainer());
  }

  /**
   * Creates an isolated container with the services required by static caches.
   *
   * @return \Drupal\Core\DependencyInjection\ContainerBuilder
   *   A new container, ready for test-specific services.
   */
  protected function createContainer(): ContainerBuilder {
    $container = new ContainerBuilder();
    // Drupal 11.5 uses this service to track drupal_static() deprecations.
    $container->set('cache.memory', new MemoryCache(new Time()));
    return $container;
  }

}
