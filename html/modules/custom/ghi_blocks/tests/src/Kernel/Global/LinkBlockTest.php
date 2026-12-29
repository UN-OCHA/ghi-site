<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Global;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\ghi_blocks\Interfaces\ConfigurableTableBlockInterface;
use Drupal\ghi_blocks\Interfaces\MultiStepFormBlockInterface;
use Drupal\ghi_blocks\Interfaces\OptionalTitleBlockInterface;
use Drupal\ghi_blocks\Plugin\Block\Generic\Links;
use Drupal\ghi_image\CropManager;
use Drupal\Tests\ghi_blocks\Kernel\BlockKernelTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the link block plugin.
 */
#[Group('ghi_blocks')]
class LinkBlockTest extends BlockKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'image'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Mock the crop manager.
    $crop_manager = $this->prophesize(CropManager::class);
    $this->container->set('ghi_image.crop_manager', $crop_manager->reveal());
    \Drupal::setContainer($this->container);
  }

  /**
   * Tests the block properties.
   */
  public function testBlockProperties() {
    $plugin = $this->getBlockPlugin();
    $this->assertInstanceOf(Links::class, $plugin);
    $this->assertInstanceOf(MultiStepFormBlockInterface::class, $plugin);
    $this->assertInstanceOf(OptionalTitleBlockInterface::class, $plugin);
    $this->assertInstanceOf(ConfigurableTableBlockInterface::class, $plugin);

    $allowed_item_types = $plugin->getAllowedItemTypes();
    $this->assertCount(1, $allowed_item_types);
    $this->assertArrayHasKey('link', $allowed_item_types);

    $this->assertArrayHasKey($plugin->getDefaultSubform(), $plugin->metadata()->configForms);
    $this->assertArrayHasKey($plugin->getTitleSubform(), $plugin->metadata()->configForms);
  }

  /**
   * Tests the block build.
   */
  public function testBlockBuild() {
    $plugin = $this->getBlockPlugin();
    $build = $plugin->buildContent();
    $this->assertEquals('item_list', $build['#theme']);
    $this->assertCount(1, $build['#items']);
    $this->assertSame('link_box', $build['#items'][0]['#theme']);
  }

  /**
   * Tests linked titles, filtered items and optional placeholders.
   */
  public function testCompactLayouts(): void {
    $item = $this->buildLinkItem(1);
    $item['config']['label'] = 'Report <example>';
    $empty = $this->buildLinkItem(2);
    $empty['config']['link']['link'] = [];
    foreach (['stacked' => 1, 'two_columns' => 2, 'three_columns' => 3] as $style => $columns) {
      $plugin = $this->createBlockPlugin('links', [
        'links' => ['links' => [$empty, $item]],
        'display' => ['display_style' => $style, 'show_thumbnails' => $columns === 2],
      ]);
      $build = $plugin->buildContent();
      $html = (string) $this->container->get('renderer')->renderRoot($build);
      $this->assertStringContainsString('ghi-compact-list__items--' . $columns, $html);
      $this->assertSame(1, substr_count($html, '<li '));
      $this->assertStringContainsString('Report &lt;example&gt;', $html);
      $this->assertStringContainsString('22 May 2024', $html);
      $this->assertStringContainsString('ghi-compact-list__external', $html);
      $this->assertStringNotContainsString('cd-button', $html);
      $this->assertSame($columns === 2, str_contains($html, '<svg'));
    }
  }

  /**
   * Tests that display settings affect only the list and its presentation.
   */
  public function testLayoutIndependentLink(): void {
    $item = $this->buildLinkItem(1);
    $title = str_repeat('Long title ', 16) . 'end';
    $item['config']['label'] = $title;
    $config = ['links' => ['links' => [$item]]];
    $original = $this->createBlockPlugin('links', $config)->buildContent();
    $config['display'] = ['display_style' => 'unknown'];
    $this->assertEquals($original, $this->createBlockPlugin('links', $config)->buildContent());
    $config['display'] = ['display_style' => 'two_columns', 'show_thumbnails' => TRUE];
    $compact = $this->createBlockPlugin('links', $config)->buildContent();
    $this->assertSame('item_list__compact', $compact['#theme']);
    $this->assertEquals($original['#items'], $compact['#items']);
    $this->assertSame($title, $original['#items'][0]['#title']);

    $renderer = $this->container->get('renderer');
    $this->assertStringNotContainsString($title, (string) $renderer->renderRoot($original));
    $this->assertStringContainsString($title . '</a>', (string) $renderer->renderRoot($compact));
  }

  /**
   * Tests that compact links respect the selected crop type.
   */
  public function testCompactThumbnails(): void {
    $this->installEntitySchema('file');
    $this->installConfig(['system', 'image']);
    $file = File::create([
      'uri' => 'public://link.png',
      'filename' => 'link.png',
      'filemime' => 'image/png',
      'status' => TRUE,
    ]);
    $file->save();
    $item = $this->buildLinkItem(1);
    foreach (['16x9' => 'card_hero', 'paper_size' => 'paper_size'] as $crop_type => $style) {
      $item['config']['image'] = ['image' => [$file->id()], 'crop_type' => $crop_type];
      $plugin = $this->createBlockPlugin('links', [
        'links' => ['links' => [$item]],
        'display' => ['display_style' => 'stacked', 'show_thumbnails' => TRUE],
      ]);
      $entry = $plugin->buildContent()['#items'][0];
      $this->assertSame('link_box', $entry['#theme']);
      $this->assertSame($style, $entry['#image_style']);
      $this->container->get('module_handler')->loadInclude('ghi_blocks', 'inc', 'ghi_blocks.theme');
      $variables = [
        'theme_hook_original' => 'link_box__compact',
        'image_style' => $entry['#image_style'],
        'image_fid' => $entry['#image_fid'],
        'show_thumbnail' => TRUE,
      ];
      ghi_blocks_preprocess_link_box($variables);
      $thumbnail = $variables['image'];
      $this->assertSame($file->getFileUri(), $thumbnail['#uri']);
      $this->assertSame('responsive_image', $thumbnail['#theme']);
      $this->assertSame($style, $thumbnail['#responsive_image_style_id']);
    }
  }

  /**
   * Tests the block with empty links.
   */
  public function testBlockBuildNoLinks() {
    $plugin = $this->getBlockPlugin(0);
    $this->assertNull($plugin->buildContent());
  }

  /**
   * Tests the block forms.
   */
  public function testBlockForms() {
    $plugin = $this->getBlockPlugin();

    $form_state = new FormState();
    $form_state->set('block', $plugin);
    $form = $plugin->linksForm([], $form_state);
    $this->assertEquals('configuration_container', $form['links']['#type']);

    $form_state->set('current_subform', 'display');
    $form = $plugin->displayForm(['#parents' => ['display']], $form_state);
    $this->assertSame('default', $form['display_style']['#default_value']);
    $this->assertFalse($form['show_thumbnails']['#default_value']);
    $this->assertArrayHasKey(':input[name="display[display_style]"]', $form['show_thumbnails']['#states']['visible']);
  }

  /**
   * Get a block plugin.
   *
   * @param int $link_count
   *   The number of link items to add.
   *
   * @return \Drupal\ghi_blocks\Plugin\Block\Generic\Links
   *   The block plugin.
   */
  private function getBlockPlugin($link_count = 1) {
    $links = $link_count > 0 ? array_map(function ($id) {
      return $this->buildLinkItem($id);
    }, range(1, $link_count)) : [];
    $configuration = [
      'links' => [
        'links' => $links,
      ],
    ];
    return $this->createBlockPlugin('links', $configuration);
  }

  /**
   * Build a link item.
   *
   * @param int $id
   *   The id to set for the link.
   *
   * @return array
   *   A configuration item for a link item.
   */
  private function buildLinkItem($id) {
    return [
      'id' => $id,
      'item_type' => 'link',
      'config' => [
        'label' => 'Test link',
        'link' => [
          'link' => [
            'label' => NULL,
            'link_type' => 'custom',
            'link_custom' => [
              'url' => 'https://google.com',
            ],
            'link_related' => [
              'target' => NULL,
            ],
          ],
        ],
        'image' => [
          'image' => [],
        ],
        'content' => [
          'date' => '2024-05-22',
          'description' => [
            'value' => '',
            'format' => 'wysiwyg_simple',
          ],
          'description_toggle' => 0,
        ],
      ],
    ];
  }

}
