<?php

namespace Drupal\Tests\ghi_hero_image\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Component\Utility\Html;
use Drupal\Core\File\FileSystemInterface;
use Drupal\crop\Entity\Crop;
use Drupal\file\Entity\File;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the project's hero markup and large derivatives with the real pipeline.
 */
#[Group('ghi_hero_image')]
class HeroResponsiveImageTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'image', 'crop', 'breakpoint', 'responsive_image'];

  /**
   * The test image URI.
   *
   * @var string
   */
  private string $imageUri = 'public://hero-responsive-test.png';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('crop');
    $this->installConfig(['system', 'file', 'image']);
    $this->container->get('theme_installer')->install(['stable', 'common_design']);
    $this->config('system.theme')->set('default', 'common_design')->save();
    $this->config('system.image')->set('toolkit', 'gd')->save();

    $directory = dirname(DRUPAL_ROOT) . '/config/';
    $manager = $this->container->get('entity_type.manager');
    $manager->getStorage('crop_type')->create(Yaml::decode(file_get_contents($directory . 'crop.type.14x5.yml')))->save();
    $hero = Yaml::decode(file_get_contents($directory . 'responsive_image.styles.hero.yml'));
    foreach ($hero['dependencies']['config'] as $name) {
      $manager->getStorage('image_style')->create(Yaml::decode(file_get_contents($directory . $name . '.yml')))->save();
    }
    $manager->getStorage('responsive_image_style')->create($hero)->save();

    $file_system = $this->container->get('file_system');
    $public = 'public://';
    $file_system->prepareDirectory($public, FileSystemInterface::CREATE_DIRECTORY);
    $image = imagecreatetruecolor(40, 40);
    imagefilledrectangle($image, 0, 0, 39, 19, imagecolorallocate($image, 255, 0, 0));
    imagefilledrectangle($image, 0, 20, 39, 39, imagecolorallocate($image, 0, 0, 255));
    imagepng($image, $this->imageUri);
  }

  /**
   * Tests source widths for mobile, tablet and desktop at 1x and 2x density.
   */
  public function testResponsiveHeroMarkup(): void {
    $build = [
      '#theme' => 'responsive_image',
      '#responsive_image_style_id' => 'hero',
      '#uri' => $this->imageUri,
      '#width' => 40,
      '#height' => 40,
      '#alt' => 'Hero image test',
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $xpath = new \DOMXPath(Html::load($html));
    $sources = $xpath->query('//source[@srcset and @sizes]');
    $this->assertGreaterThan(0, $sources->length, $html);
    $widths = [];
    foreach ($sources as $source) {
      $this->assertNotEmpty($source->getAttribute('sizes'));
      foreach (explode(',', $source->getAttribute('srcset')) as $candidate) {
        $this->assertSame(1, preg_match('/\s(\d+)w$/', trim($candidate), $matches), $candidate);
        $widths[] = (int) $matches[1];
      }
    }
    foreach ([393, 1024, 1400] as $display_width) {
      foreach ([1, 2] as $density) {
        $required = $display_width * $density;
        $suitable = array_filter($widths, static fn(int $width): bool => $width >= $required && $width <= $required * 1.5);
        $this->assertNotEmpty($suitable, "No suitably sized source for {$display_width}px at {$density}x.");
      }
    }
  }

  /**
   * Tests that the largest derivative still respects the editor's manual crop.
   */
  public function testLargeDerivativePreservesManualCrop(): void {
    $file = File::create(['uri' => $this->imageUri]);
    $file->save();
    // Select only the red region. Ignoring this crop would include blue pixels.
    Crop::create([
      'type' => '14x5',
      'entity_id' => $file->id(),
      'entity_type' => 'file',
      'uri' => $this->imageUri,
      'width' => 28,
      'height' => 10,
      'x' => 14,
      'y' => 5,
    ])->save();
    $style = ImageStyle::load('14x5_2800');
    $destination = $style->buildUri($this->imageUri);
    $this->assertTrue($style->createDerivative($this->imageUri, $destination));
    $this->assertSame([2800, 1000], array_slice(getimagesize($destination), 0, 2));
    $image = imagecreatefrompng($destination);
    $color = imagecolorsforindex($image, imagecolorat($image, 1400, 500));
    $this->assertSame(255, $color['red']);
    $this->assertSame(0, $color['blue']);
  }

}
