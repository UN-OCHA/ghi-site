<?php

namespace Drupal\ghi_blocks\Traits;

use Drupal\file\Element\ManagedFile;
use Drupal\ghi_image\CropManager;

/**
 * Provides the 16:9 image controls shared by link and document link items.
 */
trait LinkImageTrait {

  public const CROP_TYPES = ['16x9'];
  public const CROP_THUMBNAIL_STYLE = 'crop_thumbnail_2x';
  public const RESPONSIVE_IMAGE_STYLE = 'card_hero';
  public const PREVIEW_IMAGE_STYLE = '16x9_480';

  /**
   * The image crop manager.
   */
  protected CropManager $cropManager;

  /**
   * Builds a single image upload with cropping inside the AJAX wrapper.
   */
  protected function buildImageUpload(string $directory, array $file_ids): array {
    return [
      '#type' => 'managed_file',
      '#upload_location' => $directory,
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'jpg jpeg png gif'],
        'FileIsImage' => [],
      ],
      '#default_value' => $file_ids,
      '#process' => [
        [ManagedFile::class, 'processManagedFile'],
        [static::class, 'processImageCrop'],
      ],
    ];
  }

  /**
   * Adds the crop editor for the file resolved by the managed file widget.
   */
  public static function processImageCrop(array $element): array {
    if (empty($element['#files'])) {
      return $element;
    }

    // Refresh the crop editor on upload and removal, but submit its values as
    // a sibling because managed_file validation reduces its value to file IDs.
    $element['image_crop'] = [
      '#type' => 'ghi_image_crop',
      '#parents' => array_merge(array_slice($element['#parents'], 0, -1), ['image_crop']),
      '#file' => reset($element['#files']),
      '#crop_type_list' => self::CROP_TYPES,
      '#crop_preview_image_style' => self::CROP_THUMBNAIL_STYLE,
      '#show_default_crop' => TRUE,
      '#show_crop_area' => TRUE,
      '#inline_single_crop' => TRUE,
      '#warn_multiple_usages' => TRUE,
      '#weight' => 100,
    ];
    return $element;
  }

  /**
   * Applies a crop only when the editor accepts the item.
   */
  protected function submitImageCrop(array $values, string $mode): void {
    $crop = $values['image_crop'] ?? [];
    if (!in_array($mode, ['add_item', 'edit_item'], TRUE) || empty($crop['file-uri'])) {
      return;
    }
    foreach (self::CROP_TYPES as $crop_type) {
      $this->cropManager->processCropSubmit($crop['file-uri'], $crop_type, $crop);
    }
  }

}
