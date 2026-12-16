<?php

namespace Drupal\Tests\hpc_security\Unit;

use Drupal\Core\Asset\AssetResolverInterface;
use Drupal\Core\Asset\AttachedAssets;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Language\Language;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\hpc_security\Asset\HpcAssetResolver;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests asset delegation through the security decorator.
 */
#[Group('hpc_security')]
class HpcAssetResolverTest extends UnitTestCase {

  /**
   * Tests forwarding the CSS language and dependency options.
   */
  #[DataProvider('providerAssetOptions')]
  public function testGetCssAssets(?string $language_id, bool $with_dependencies): void {
    $assets = new AttachedAssets();
    $language = $language_id === NULL ? NULL : new Language(['id' => $language_id]);
    $css = ['example.css' => ['type' => 'file']];
    $inner = $this->createMock(AssetResolverInterface::class);
    $inner->expects($this->once())
      ->method('getCssAssets')
      ->with($this->identicalTo($assets), FALSE, $this->identicalTo($language), $with_dependencies)
      ->willReturn($css);

    $resolver = new HpcAssetResolver($inner);
    $this->assertSame($css, $resolver->getCssAssets($assets, FALSE, $language, $with_dependencies));
  }

  /**
   * Tests forwarding JS options when the route does not use a CSP header.
   */
  #[DataProvider('providerAssetOptions')]
  public function testGetJsAssets(?string $language_id, bool $with_dependencies): void {
    require_once DRUPAL_ROOT . '/modules/custom/hpc_security/hpc_security.module';

    $route_match = $this->createMock(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturn('system.js_asset');
    $container = new ContainerBuilder();
    $container->set('current_route_match', $route_match);
    \Drupal::setContainer($container);

    $assets = new AttachedAssets();
    $language = $language_id === NULL ? NULL : new Language(['id' => $language_id]);
    $js = [['header.js' => ['type' => 'file']], ['footer.js' => ['type' => 'file']]];
    $inner = $this->createMock(AssetResolverInterface::class);
    $inner->expects($this->once())
      ->method('getJsAssets')
      ->with($this->identicalTo($assets), FALSE, $this->identicalTo($language), $with_dependencies)
      ->willReturn($js);

    $resolver = new HpcAssetResolver($inner);
    $this->assertSame($js, $resolver->getJsAssets($assets, FALSE, $language, $with_dependencies));
  }

  /**
   * Provides asset languages and dependency options.
   */
  public static function providerAssetOptions(): array {
    return [
      'default language with dependencies' => [NULL, TRUE],
      'default language without dependencies' => [NULL, FALSE],
      'explicit language with dependencies' => ['fr', TRUE],
      'explicit language without dependencies' => ['fr', FALSE],
    ];
  }

  /**
   * Tests that font assets and the requested language are passed unchanged.
   */
  #[DataProvider('providerFontAssets')]
  public function testGetFontAssets(?string $language_id): void {
    $assets = new AttachedAssets();
    $language = $language_id === NULL ? NULL : new Language(['id' => $language_id]);
    $fonts = [['url' => 'fonts/example.woff2']];
    $inner = $this->createMock(AssetResolverInterface::class);
    $inner->expects($this->once())
      ->method('getFontAssets')
      ->with($this->identicalTo($assets), $this->identicalTo($language))
      ->willReturn($fonts);

    $resolver = new HpcAssetResolver($inner);
    $this->assertSame($fonts, $resolver->getFontAssets($assets, $language));
  }

  /**
   * Provides default and explicit asset languages.
   */
  public static function providerFontAssets(): array {
    return [
      'default language' => [NULL],
      'explicit language' => ['fr'],
    ];
  }

}
