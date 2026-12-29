<?php

namespace Drupal\Tests\ghi_blocks\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\ghi_blocks\Element\CarouselItem;
use Drupal\ghi_blocks\Plugin\ConfigurationContainerItem\DocumentLink;
use Drupal\ghi_blocks\Plugin\ConfigurationContainerItem\Link;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests image upload constraints in block configuration forms.
 */
#[Group('ghi_blocks')]
class ImageUploadValidationTest extends BlockKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file'];

  /**
   * Tests allowed extensions and image validation in block upload forms.
   */
  public function testImageUploadConstraints(): void {
    $form_state = new FormState();
    $form_state->setUserInput([]);
    $complete_form = [];
    $form_state->setCompleteForm($complete_form);
    $element = [
      '#parents' => ['item'],
      '#array_parents' => ['item'],
      '#default_value' => ['url' => 'https://example.com'],
    ];
    $carousel = CarouselItem::processCarouselItem($element, $form_state);
    $link = new Link([], 'link', ['label' => 'Link']);
    $link_form = $link->buildForm($element, $form_state);
    $document = new DocumentLink([], 'document_link', ['label' => 'Document link']);
    $document_form = $document->buildForm($element, $form_state);
    $link_constraints = $link_form['image']['image']['#upload_validators'];
    $this->assertSame($link_constraints, $document_form['image']['thumbnail']['#upload_validators']);

    $validator = $this->container->get('file.validator');
    $fixtures = DRUPAL_ROOT . '/core/tests/fixtures/files/';
    foreach ([$carousel['image']['#upload_validators'], $link_constraints] as $constraints) {
      $this->assertArrayHasKey('FileExtension', $constraints);
      $this->assertArrayNotHasKey('file_validate_extensions', $constraints);

      foreach (['jpg', 'jpeg', 'png', 'gif', 'pdf', 'php'] as $extension) {
        // Use valid image data even for rejected filenames so only the
        // extension constraint can fail.
        $format = in_array($extension, ['png', 'gif'], TRUE) ? $extension : 'jpg';
        $file = File::create([
          'filename' => 'upload.' . $extension,
          'uri' => $fixtures . 'image-test.' . $format,
        ]);
        $violations = $validator->validate($file, $constraints);
        $expected_count = in_array($extension, ['pdf', 'php']) ? 1 : 0;
        $this->assertCount($expected_count, $violations, 'Extension: ' . $extension);
      }
    }

    $invalid = File::create([
      'filename' => 'upload.png',
      'uri' => $fixtures . 'invalid-img-test.png',
    ]);
    $this->assertCount(1, $validator->validate($invalid, $link_constraints));
  }

}
