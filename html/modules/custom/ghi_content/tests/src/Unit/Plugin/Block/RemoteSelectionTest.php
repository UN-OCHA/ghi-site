<?php

namespace Drupal\Tests\ghi_content\Unit\Plugin\Block;

use Drupal\Core\Form\FormState;
use Drupal\ghi_content\Plugin\Block\ContentBlockBase;
use Drupal\ghi_content\RemoteContent\RemoteContentInterface;
use Drupal\ghi_content\RemoteSource\RemoteSourceInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests dependent choices when confirming a replacement reference.
 */
#[Group('ghi_content')]
class RemoteSelectionTest extends UnitTestCase {

  /**
   * Both source identity and content ID determine dependent invalidation.
   */
  public function testDependentSelection(): void {
    $source = $this->createMock(RemoteSourceInterface::class);
    $source->method('getPluginId')->willReturn('source_a');
    $previous = $this->createMock(RemoteContentInterface::class);
    $previous->method('getSource')->willReturn($source);
    $previous->method('getId')->willReturn(42);
    $dependents = ['article' => ['paragraph', 'paragraph_id'], 'document' => ['chapter', 'chapter_id']];
    foreach ($dependents as $type => [$step, $field]) {
      $references = [['source_a', '42', FALSE], ['source_a', '43', TRUE], ['source_b', '42', TRUE]];
      foreach ($references as [$source_id, $id, $changed]) {
        $element = [
          '#type' => 'remote_' . $type,
          '#parents' => ['selection', $type],
          '#default_value' => $previous,
          '#ghi_remote_selection_reset' => [$step, $field],
        ];
        $state = new FormState();
        $state->setValue(['selection', $type], ['remote_source' => $source_id, $type . '_id' => $id]);
        $state->setValue($step, [$field => 99, 'label' => 'Keep']);
        $state->set(['storage', $step], [$field => 99, 'label' => 'Keep']);
        $state->setTemporaryValue($step, [$field => 99, 'label' => 'Keep']);
        $state->set(['current_settings', $step], [$field => 99, 'label' => 'Keep']);
        ContentBlockBase::validateRemoteSelection($element, $state);
        $expected = [$field => $changed ? NULL : 99, 'label' => 'Keep'];
        $this->assertSame($expected, $state->getValue($step));
        $this->assertSame($expected, $state->get(['storage', $step]));
        $this->assertSame($expected, $state->getTemporaryValue($step));
        $this->assertSame($expected, $state->get(['current_settings', $step]));
      }
    }
  }

}
