<?php

namespace Drupal\Tests\ghi\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Asset\LibraryDependencyResolver;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Finder\Finder;

/**
 * Checks common JavaScript API dependencies across custom libraries and SDCs.
 *
 * This source check catches undeclared dependencies even when another library
 * on a browser-test page happens to load the required API first. Browser tests
 * remain responsible for interactions and APIs outside this explicit rule set.
 */
#[Group('ghi')]
final class FrontendLibraryDependenciesTest extends UnitTestCase {

  /**
   * Known JavaScript APIs and the libraries that provide them.
   */
  private const API_LIBRARIES = [
    '/\bjQuery\b/' => 'core/jquery',
    '/\bDrupal\b/' => 'core/drupal',
    '/\bdrupalSettings\b/' => 'core/drupalSettings',
    '/(?<![\w$.])once\b|\bwindow\.once\b/' => 'core/once',
    '/\bDrupal\.(?:ajax|Ajax|AjaxCommands)\b/' => 'core/drupal.ajax',
    '/\bDrupal\.states\b/' => 'core/drupal.states',
    '/\bDrupal\.debounce\b/' => 'core/drupal.debounce',
    '/\bDrupal\.ProgressBar\b/' => 'core/drupal.progress',
    '/\.drupalSetSummary\s*\(/' => 'core/drupal.form',
    '/\.uniqueId\s*\(|:focusable\b/' => 'core/internal.jquery_ui',
    '/\bmapboxgl\./' => 'ghi_blocks/mapbox_gl',
    '/\btippy\s*\(/' => 'hpc_common/tippy.js',
    '/\bd3\./' => 'hpc_common/d3',
    '/\bSortable\b/' => 'core/sortable',
    '/\bTagify\b/' => 'tagify/tagify',
    '/\bSparkLine\b/' => 'hpc_common/sparkline',
    '/\bsorttable\b/' => 'common_design_subtheme/sorttable',
    '/\bDrupal\.GhiBlockSettings\b/' => 'common_design_subtheme/block.settings',
    '/\bDrupal\.hpcTooltips\b/' => 'hpc_common/tooltip',
    '/\bDrupal\.CommonDesignSubtheme\b/' => 'common_design_subtheme/global-styling',
    '/\bDrupal\.TableSearch\b/' => 'common_design_subtheme/ghi-table-search',
    '/\bDrupal\.theme\(\s*[\'"](?:number|amount|percent|mapPlanCard|table)[\'"]/' => 'ghi_blocks/theme',
  ];

  /**
   * Tests APIs used by custom scripts have direct or transitive dependencies.
   */
  public function testCustomJavaScriptDependencies(): void {
    $libraries = [];
    $custom_libraries = [];
    $scripts = [];
    // Core discovery excludes starter templates and applies Drupal's normal
    // extension precedence when multiple directories contain the same name.
    $extension_discovery = new ExtensionDiscovery(DRUPAL_ROOT, FALSE, [], 'sites/default');
    $extensions = $extension_discovery->scan('module', FALSE) + $extension_discovery->scan('theme', FALSE);
    $files = [new \SplFileInfo(DRUPAL_ROOT . '/core/core.libraries.yml')];
    foreach ($extensions as $name => $extension) {
      $path = DRUPAL_ROOT . '/' . $extension->getPath() . '/' . $name . '.libraries.yml';
      if (is_file($path)) {
        $files[] = new \SplFileInfo($path);
      }
    }

    foreach ($files as $file) {
      $extension = basename($file->getFilename(), '.libraries.yml');
      foreach (Yaml::decode(file_get_contents($file->getPathname())) as $name => $definition) {
        $id = $extension . '/' . $name;
        $libraries[$id] = $definition;
        if ($this->isCustomPath($file->getPathname())) {
          $custom_libraries[] = $id;
          foreach (array_keys($definition['js'] ?? []) as $source) {
            // External and vendor assets are owned by their library packages.
            if (str_starts_with($source, '/') || str_starts_with($source, 'libraries/') || str_contains($source, '://')) {
              continue;
            }
            $path = $file->getPath() . '/' . $source;
            if (is_file($path)) {
              $scripts[$id][] = $path;
            }
          }
        }
      }
    }

    // SDC JavaScript is attached automatically; its dependencies live in the
    // component metadata rather than an extension's libraries.yml file.
    $components = (new Finder())->files()->name('*.component.yml')->exclude(['tests', 'node_modules'])->in([
      DRUPAL_ROOT . '/modules/custom',
      DRUPAL_ROOT . '/themes/custom',
    ]);
    foreach ($components as $file) {
      $name = basename($file->getFilename(), '.component.yml');
      $path = $file->getPath() . '/' . $name . '.js';
      if (!is_file($path)) {
        continue;
      }
      preg_match('~/(?:modules|themes)/custom/([^/]+)/~', $path, $matches);
      $id = 'core/components.' . $matches[1] . '--' . $name;
      $definition = Yaml::decode(file_get_contents($file->getPathname()));
      $libraries[$id] = $definition['libraryOverrides'] ?? [];
      $custom_libraries[] = $id;
      $scripts[$id][] = $path;
    }

    $discovery = $this->createMock(LibraryDiscoveryInterface::class);
    $discovery->method('getLibraryByName')->willReturnCallback(function (string $extension, string $name) use ($libraries): array {
      $id = $extension . '/' . $name;
      if (!isset($libraries[$id])) {
        $this->fail('Undeclared library dependency: ' . $id);
      }
      return $libraries[$id];
    });
    $resolver = new LibraryDependencyResolver($discovery);
    $missing = [];
    foreach ($custom_libraries as $id) {
      $dependencies = $resolver->getLibrariesWithDependencies([$id]);
      foreach ($scripts[$id] ?? [] as $path) {
        $source = preg_replace('~/\*.*?\*/|(?m)^\h*//[^\r\n]*~s', '', file_get_contents($path));
        foreach (self::API_LIBRARIES as $pattern => $dependency) {
          if (preg_match($pattern, $source) && !in_array($dependency, $dependencies, TRUE)) {
            $missing[] = $id . ' uses ' . $dependency . ' in ' . str_replace(DRUPAL_ROOT . '/', '', $path);
          }
        }
      }
    }

    $this->assertNotEmpty($scripts, 'Custom JavaScript libraries were discovered.');
    $this->assertSame([], $missing, implode("\n", $missing));
  }

  /**
   * Checks whether a path belongs to custom modules or themes.
   *
   * @param string $path
   *   The absolute path.
   *
   * @return bool
   *   Whether the path is custom code.
   */
  private function isCustomPath(string $path): bool {
    return str_starts_with($path, DRUPAL_ROOT . '/modules/custom/') || str_starts_with($path, DRUPAL_ROOT . '/themes/custom/');
  }

}
