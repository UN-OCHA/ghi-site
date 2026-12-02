<?php

namespace Drupal\Tests\ghi_gho\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\ghi_gho\Entity\GhoYear;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests publication decisions, revisions and protected administration routes.
 */
#[Group('ghi_gho')]
class GhoYearTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'ghi_gho'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('gho_year');
    $this->installConfig(['system']);
  }

  /**
   * Tests missing years, safe defaults and immediately effective transitions.
   */
  public function testPublicationLifecycle(): void {
    $publication = $this->container->get('ghi_gho.publication');
    $metadata = new CacheableMetadata();
    $this->assertFalse($publication->isPublished(2027, $metadata));
    $this->assertContains('gho_year_list', $metadata->getCacheTags());

    $year = GhoYear::create(['year' => 2027]);
    $year->save();
    $this->assertFalse($year->isPublished());
    $this->assertFalse($publication->isPublished(2027));
    $first_revision = $year->getRevisionId();

    $account = User::create(['name' => 'Publication manager']);
    $account->save();
    $this->container->get('current_user')->setAccount($account);
    $year->setPublished();
    $year->setRevisionLogMessage('Approved for launch.');
    $year->save();
    $this->assertTrue($publication->isPublished(2027));
    $this->assertNotEquals($first_revision, $year->getRevisionId());
    $this->assertEquals($account->id(), $year->getRevisionUserId());
    $storage = $this->container->get('entity_type.manager')->getStorage('gho_year');
    $this->assertFalse($storage->loadRevision($first_revision)->isPublished());
    $published_revision = $year->getRevisionId();
    $year->setUnpublished();
    $year->setRevisionLogMessage('Withdrawn.');
    $year->save();
    $this->assertFalse($publication->isPublished(2027));
    $this->assertTrue($storage->loadRevision($published_revision)->isPublished());
    $this->assertSame('Approved for launch.', $storage->loadRevision($published_revision)->getRevisionLogMessage());
  }

  /**
   * Tests primary-key uniqueness even when entity validation is bypassed.
   */
  public function testDuplicateYearIsRejected(): void {
    GhoYear::create(['year' => 2027])->save();
    $this->expectException(EntityStorageException::class);
    GhoYear::create(['year' => 2027])->save();
  }

  /**
   * Tests storage cannot accidentally generate the next year as a serial ID.
   */
  public function testYearMustBeExplicit(): void {
    $this->expectException(EntityStorageException::class);
    GhoYear::create([])->save();
  }

  /**
   * Tests that a saved year cannot be renamed programmatically.
   */
  public function testYearIsImmutable(): void {
    $year = GhoYear::create(['year' => 2027]);
    $year->save();
    $year->set('year', 2028);
    $this->expectException(EntityStorageException::class);
    $year->save();
  }

  /**
   * Tests that unpublished years are never anonymously viewable entities.
   */
  public function testYearAccess(): void {
    $year = GhoYear::create(['year' => 2027]);
    $year->save();
    $this->assertFalse($year->access('view'));
    $this->assertFalse($year->access('update'));
    $this->assertFalse($year->access('view all revisions'));
  }

  /**
   * Tests creating and changing a decision invalidate cached public results.
   */
  public function testPublicationCacheInvalidation(): void {
    $cache = $this->container->get('cache.default');
    $cache->set('missing_year', [], Cache::PERMANENT, ['gho_year_list']);
    $year = GhoYear::create(['year' => 2027]);
    $year->save();
    $this->assertFalse($cache->get('missing_year'));
    $cache->set('draft_year', [], Cache::PERMANENT, ['gho_year_list']);
    $year->setPublished();
    $year->save();
    $this->assertFalse($cache->get('draft_year'));
    $cache->set('published_year', ['visible'], Cache::PERMANENT, ['gho_year_list']);
    $year->setUnpublished();
    $year->save();
    $this->assertFalse($cache->get('published_year'));
  }

}
