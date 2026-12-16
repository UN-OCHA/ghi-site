<?php

namespace Drupal\Tests\ghi_form_elements\Unit;

use Drupal\Core\Form\FormState;
use Drupal\ghi_form_elements\Form\WizardBase;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests instructions for completed and editable wizard values.
 */
#[Group('ghi_form_elements')]
class WizardBaseTest extends UnitTestCase {

  /**
   * Completed values keep their data while current-step help remains visible.
   */
  public function testCompletedStepDescriptions(): void {
    $instruction = $this->randomString();
    $form = [
      '#completed_steps' => ['source', 'article', 'title'],
      'source' => ['#disabled' => TRUE, '#description' => $instruction, '#value' => 'cm'],
      'article' => [
        '#disabled' => TRUE,
        '#description' => ['#markup' => $instruction],
        '#value' => 'Article (42)',
        '#id' => 'article',
        '#attributes' => ['aria-describedby' => 'article--description article--error'],
      ],
      'title' => ['#disabled' => FALSE, '#description' => $instruction],
      'team' => ['#description' => $instruction],
    ];
    $built = WizardBase::hideCompletedStepDescriptions($form, new FormState());
    $this->assertArrayNotHasKey('#description', $built['source']);
    $this->assertArrayNotHasKey('#description', $built['article']);
    $this->assertSame('Article (42)', $built['article']['#value']);
    $this->assertSame('article--error', $built['article']['#attributes']['aria-describedby']);
    $this->assertSame($instruction, $built['title']['#description']);
    $this->assertSame($instruction, $built['team']['#description']);
  }

  /**
   * A source locked to its only option still explains that on the first step.
   */
  public function testInitialAutomaticChoice(): void {
    $instruction = $this->randomString();
    $form = ['source' => ['#disabled' => TRUE, '#description' => $instruction]];
    $this->assertSame($form, WizardBase::hideCompletedStepDescriptions($form, new FormState()));
  }

}
