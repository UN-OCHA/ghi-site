<?php

namespace Drupal\Tests\ghi_form_elements\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityAutocompleteMatcherInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\ghi_form_elements\AutocompleteMetadataMatcher;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that restricted labels never become new autocomplete suggestions.
 */
#[Group('ghi_form_elements')]
class AutocompleteMetadataMatcherTest extends UnitTestCase {

  /**
   * Inaccessible and deleted candidates are removed without exposing titles.
   */
  public function testRestrictedSuggestions(): void {
    $visible = $this->createMock(TermInterface::class);
    $visible->method('id')->willReturn(1);
    $visible->method('label')->willReturn('Visible');
    $visible->method('access')->with('view label')->willReturn(TRUE);
    $restricted = $this->createMock(TermInterface::class);
    $restricted->method('access')->with('view label')->willReturn(FALSE);
    $restricted->expects($this->never())->method('label');
    $inner = $this->createMock(EntityAutocompleteMatcherInterface::class);
    $inner->method('getMatches')->willReturn([
      ['value' => 'Restricted (2)', 'label' => 'Restricted'],
      ['value' => 'Deleted (3)', 'label' => 'Deleted'],
      ['value' => 'Visible (1)', 'label' => 'Visible'],
    ]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn([1 => $visible, 2 => $restricted]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('taxonomy_term')->willReturn($storage);
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->willReturnArgument(0);
    $container = new ContainerBuilder();
    $container->set('entity.repository', $repository);
    \Drupal::setContainer($container);
    $matcher = new AutocompleteMetadataMatcher($inner, $manager);
    $results = $matcher->getMatches('taxonomy_term', 'default', [], 'Visible');
    $this->assertCount(1, $results);
    $this->assertSame('Visible (1)', $results[0]['value']);
    $this->assertSame('Visible', $results[0]['tagify']['title']);
  }

}
