<?php

namespace Drupal\Tests\ghi_blocks\Kernel\Global;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Element;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\ghi_blocks\Element\DocumentLink;
use Drupal\ghi_blocks\Interfaces\ConfigurableTableBlockInterface;
use Drupal\ghi_blocks\Interfaces\MultiStepFormBlockInterface;
use Drupal\ghi_blocks\Interfaces\OverrideDefaultTitleBlockInterface;
use Drupal\ghi_blocks\Plugin\Block\Generic\DocumentLinks;
use Drupal\ghi_image\CropManager;
use Drupal\Tests\ghi_blocks\Kernel\BlockKernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the document links block plugin.
 */
#[Group('ghi_blocks')]
class DocumentLinksBlockTest extends BlockKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'image'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->set('ghi_image.crop_manager', $this->createMock(CropManager::class));
  }

  /**
   * Tests the block properties.
   */
  public function testBlockProperties() {
    $plugin = $this->getBlockPlugin();
    $this->assertInstanceOf(DocumentLinks::class, $plugin);
    $this->assertInstanceOf(MultiStepFormBlockInterface::class, $plugin);
    $this->assertInstanceOf(OverrideDefaultTitleBlockInterface::class, $plugin);
    $this->assertInstanceOf(ConfigurableTableBlockInterface::class, $plugin);

    $allowed_item_types = $plugin->getAllowedItemTypes();
    $this->assertCount(2, $allowed_item_types);
    $this->assertArrayHasKey('item_group', $allowed_item_types);
    $this->assertArrayHasKey('document_link', $allowed_item_types);

    $this->assertArrayHasKey($plugin->getDefaultSubform(), $plugin->metadata()->configForms);
    $this->assertArrayHasKey($plugin->getTitleSubform(), $plugin->metadata()->configForms);
  }

  /**
   * Tests the block build.
   */
  public function testBlockBuild() {
    $documents = $this->buildDocuments(['https://reliefweb.int/attachments/6dd62008-8c17-4c33-ba23-d2eeedbde292/Sudan%20Regional%20RRP%202024.pdf']);
    $plugin = $this->getBlockPlugin($documents);
    $build = $plugin->buildContent();
    $this->assertCount(1, $build);
    $this->assertEquals('tab_container', $build[0]['#theme']);
    $this->assertEquals('Related documents', $build[0]['#tabs'][0]['title']['#markup']);

    $plugin = $this->getBlockPlugin($documents, 'https://reliefweb.int');
    $build = $plugin->buildContent();
    $this->assertCount(2, $build);
    $this->assertIsArray($build[1]);
    $this->assertEquals('link', $build[1]['#type']);
    $this->assertEquals('View all publications', $build[1]['#title']);
    $this->assertInstanceOf(Url::class, $build[1]['#url']);
  }

  /**
   * Tests the block build with no documents.
   */
  public function testBlockBuildNoDocuments() {
    $plugin = $this->getBlockPlugin();
    $build = $plugin->buildContent();
    $this->assertNull($build);

    $plugin = $this->getBlockPlugin($this->buildDocuments());
    $build = $plugin->buildContent();
    $this->assertNull($build);
  }

  /**
   * Tests full titles and accessible language choices in compact document tabs.
   */
  #[DataProvider('compactLayouts')]
  public function testCompactDocuments(string $layout, int $columns): void {
    $documents = $this->buildDocuments(['https://example.org/report.pdf', 'https://example.org/update.pdf']);
    $title = 'A long report title that exceeds the limit of the original layout';
    $documents[1]['config']['label'] = $title;
    $documents[1]['config']['value']['file_details']['English']['filesize'] = 2048;
    $documents[2]['config']['label'] = 'Update';
    $documents[2]['config']['value']['file_details']['Français'] = [
      'target_url' => 'https://example.org/fr',
      'filetype' => 'html',
    ];
    $documents[2]['config']['value']['file_details']['Español'] = [
      'target_url' => 'https://example.org/es',
      'disabled' => TRUE,
    ];
    $plugin = $this->createBlockPlugin('generic_document_links', [
      'documents' => ['documents' => $documents],
      'display' => ['display_style' => $layout, 'publications_url' => 'https://example.org'],
    ]);
    $build = $plugin->buildContent();
    $this->assertSame('View all publications', (string) $build[1]['#title']);
    $tab = $build[0]['#tabs'][0];
    $this->assertSame('Related documents', $tab['title']['#markup']);
    $original = $this->getBlockPlugin($documents)->buildContent()[0]['#tabs'][0]['items'];
    $this->assertSame($original['#items'], $tab['items']['#items']);
    $this->assertSame(['English', 'Français'], array_keys($original['#items'][1]['#document']['file_details']));
    $this->assertSame('English, Français', $plugin->getItemTypePluginForColumn($documents[2])->preview('configured_languages'));
    $original_html = (string) $this->container->get('renderer')->renderRoot($original);
    $this->assertStringContainsString('data-cd-toggable="Download PDF"', $original_html);
    $this->assertStringContainsString('data-cd-toggable="Download"', $original_html);
    $this->assertStringNotContainsString($title, $original_html);
    $html = (string) $this->container->get('renderer')->renderRoot($tab['items']);
    $this->assertStringContainsString('ghi-compact-list__items--' . $columns, $html);
    $this->assertStringContainsString($title . '</a>', $html);
    $this->assertStringContainsString('06 Feb 2024 | English | PDF | 2', $html);
    $this->assertSame(1, substr_count($html, 'data-cd-toggable='));
    $this->assertStringContainsString('data-cd-toggable="Download"', $html);
    $this->assertStringContainsString('aria-label="Update — English | PDF', $html);
    $this->assertStringContainsString('aria-label="Update — Français | HTML (opens in a new tab)"', $html);
    $this->assertStringNotContainsString('example.org/es', $html);
    $this->assertSame(3, substr_count($html, '<a '));
    $this->assertSame(2, substr_count($html, 'download='));
  }

  /**
   * Provides compact display settings and their column counts.
   */
  public static function compactLayouts(): array {
    return [
      ['stacked', 1],
      ['two_columns', 2],
      ['three_columns', 3],
    ];
  }

  /**
   * Tests single-target legacy data and groups with no active destinations.
   */
  public function testCompactLegacyDocument(): void {
    $documents = $this->buildDocuments(['https://example.org/report.pdf']);
    $documents[1]['config']['value'] = ['target_url' => 'https://example.org/report.pdf?version=1'];
    $configuration = [
      'documents' => ['documents' => $documents],
      'display' => ['display_style' => 'stacked'],
    ];
    $plugin = $this->createBlockPlugin('generic_document_links', $configuration);
    $this->assertSame('English', $plugin->getItemTypePluginForColumn($documents[1])->preview('configured_languages'));
    $build = $plugin->buildContent();
    $items = $build[0]['#tabs'][0]['items'];
    $html = (string) $this->container->get('renderer')->renderRoot($items);
    $this->assertStringContainsString('English | PDF', $html);
    $this->assertStringNotContainsString('data-cd-toggable', $html);
    $configuration['documents']['documents'][1]['config']['value']['disabled'] = TRUE;
    $plugin = $this->createBlockPlugin('generic_document_links', $configuration);
    $this->assertSame('', $plugin->getItemTypePluginForColumn($configuration['documents']['documents'][1])->preview('configured_languages'));
    $this->assertNull($plugin->buildContent());
  }

  /**
   * Tests file usage when switching layouts and removing a document block.
   */
  public function testDocumentThumbnail(): void {
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'image']);
    $file = File::create([
      'uri' => 'public://report.png',
      'filename' => 'report.png',
      'filemime' => 'image/png',
      'status' => FALSE,
    ]);
    $file->save();
    $owner = $this->createMock(EntityInterface::class);
    $owner->method('getEntityTypeId')->willReturn('node');
    $owner->method('id')->willReturn(42);
    $documents = $this->buildDocuments(['https://example.org/report.pdf']);
    $documents[1]['config']['thumbnail'] = [$file->id()];
    $component = $this->createSectionComponent('generic_document_links', [
      'documents' => ['documents' => $documents],
      'display' => ['display_style' => 'two_columns', 'show_thumbnails' => TRUE],
    ]);
    $plugin = $component->getPlugin();
    $uuid = $component->getUuid();
    $plugin->postSave($owner, $uuid);
    $this->assertTrue(File::load($file->id())->isPermanent());
    $item = $plugin->getItemTypePluginForColumn($documents[1]);
    $preview = $item->preview('thumbnail');
    $this->assertSame('16x9_480', $preview['#style_name']);
    $this->assertSame($file->getFileUri(), $preview['#uri']);
    $this->assertSame($file->getCacheTags(), $preview['#cache']['tags']);
    $tab = $plugin->buildContent()[0]['#tabs'][0]['items'];
    $this->assertSame('document_link_box', $tab['#items'][0]['#theme']);
    $variables = [
      'theme_hook_original' => 'document_link_box__compact',
      'document' => $tab['#items'][0] + ['#show_thumbnail' => TRUE],
    ];
    $this->container->get('module_handler')->loadInclude('ghi_blocks', 'inc', 'ghi_blocks.theme');
    ghi_blocks_preprocess_document_link_box($variables);
    ghi_blocks_preprocess_document_link_box__compact($variables);
    $thumbnail = $variables['thumbnail'];
    $this->assertSame($file->getFileUri(), $thumbnail['#uri']);
    $this->assertSame('responsive_image', $thumbnail['#theme']);
    $this->assertSame('card_hero', $thumbnail['#responsive_image_style_id']);

    $original = $this->getBlockPlugin($documents);
    $original->postSave($owner, $uuid);
    $this->assertNotNull(File::load($file->id()));
    $original->postDelete($owner, $uuid);
    $this->assertNull(File::load($file->id()));
    $this->assertNull($item->preview('thumbnail'));
  }

  /**
   * Tests crop controls on upload, item submission and file removal.
   */
  public function testDocumentCrop(): void {
    $this->installEntitySchema('file');
    $file = File::create(['uri' => 'public://report.png', 'filemime' => 'image/png']);
    $crop = [
      'file-uri' => $file->getFileUri(),
      'crop_wrapper' => [
        '16x9' => ['crop_container' => ['values' => ['crop_applied' => 1, 'width' => 800, 'height' => 450]]],
      ],
    ];
    $manager = $this->createMock(CropManager::class);
    $manager->expects($this->exactly(2))->method('processCropSubmit')->with($file->getFileUri(), '16x9', $crop);
    $this->container->set('ghi_image.crop_manager', $manager);
    $documents = $this->buildDocuments(['https://example.org/report.pdf']);
    $item = $this->getBlockPlugin($documents)->getItemTypePluginForColumn($documents[1]);
    $state = new FormState();
    $form = $item->buildForm(['#parents' => ['plugin_config'], '#array_parents' => ['plugin_config']], $state);
    $upload = $form['image']['thumbnail'];
    $process = end($upload['#process']);
    $upload['#files'] = [$file];
    $widget = $process($upload)['image_crop'];
    $this->assertSame('ghi_image_crop', $widget['#type']);
    $this->assertSame($file, $widget['#file']);
    $this->assertSame(['16x9'], $widget['#crop_type_list']);
    $this->assertTrue($widget['#inline_single_crop']);
    $this->assertSame('crop_thumbnail_2x', $widget['#crop_preview_image_style']);
    $this->assertSame(['plugin_config', 'image_crop'], $widget['#parents']);
    $item->submitForm(['image_crop' => $crop], 'add_item');
    $item->submitForm(['image_crop' => $crop], 'edit_item');
    $item->submitForm(['image_crop' => $crop], 'edit_item_filter');
    $upload['#files'] = [];
    $this->assertArrayNotHasKey('image_crop', $process($upload));
    $item->submitForm(['thumbnail' => []], 'edit_item');
  }

  /**
   * Tests the block forms.
   */
  public function testBlockForms() {
    $plugin = $this->getBlockPlugin();

    $form_state = new FormState();
    $form_state->set('block', $plugin);
    $form = $plugin->documentsForm(['#parents' => []], $form_state);
    $this->assertArrayHasKey('documents', $form);
    $this->assertSame(['label', 'formatted_date', 'configured_languages', 'thumbnail'], array_keys($form['documents']['#preview']['columns']));
    $documents = $this->buildDocuments(['https://example.org/report.pdf']);
    $item = $plugin->getItemTypePluginForColumn($documents[1]);
    $this->assertNull($item->preview('thumbnail'));
    $fields = $item->buildForm(['#parents' => ['plugin_config'], '#array_parents' => ['plugin_config']], $form_state);
    $this->assertSame(['label', 'document_tabs', 'document', 'image'], Element::children($fields, TRUE));
    $this->assertSame('vertical_tabs', $fields['document_tabs']['#type']);
    $this->assertSame('document_tabs', $fields['document']['#group']);
    $this->assertSame('document_tabs', $fields['image']['#group']);
    $this->assertTrue($fields['document']['#open']);
    $this->assertSame(['plugin_config', 'value'], $fields['document']['value']['#parents']);
    $this->assertSame(['plugin_config', 'thumbnail'], $fields['image']['thumbnail']['#parents']);
    $this->assertFalse($fields['image']['thumbnail']['#required'] ?? FALSE);

    $form = $plugin->displayForm(['#parents' => []], $form_state);
    $this->assertArrayHasKey('publications_url', $form);
  }

  /**
   * Get a block plugin.
   *
   * @param array $documents
   *   The documents configuration to add to the plugin.
   * @param string $publications_url
   *   The url where external publications can be found.
   *
   * @return \Drupal\ghi_blocks\Plugin\Block\Generic\DocumentLinks
   *   The block plugin.
   */
  private function getBlockPlugin($documents = [], $publications_url = '') {
    $configuration = [
      'documents' => [
        'documents' => $documents,
      ],
      'display' => [
        'publications_url' => $publications_url,
      ],
    ];
    return $this->createBlockPlugin('generic_document_links', $configuration);
  }

  /**
   * Build a widget configuration.
   *
   * @param string[] $urls
   *   The document urls.
   *
   * @return array
   *   The configuration array for the documents.
   */
  private function buildDocuments($urls = []) {
    if (empty($urls)) {
      return [];
    }
    $documents = [
      [
        'item_type' => 'item_group',
        'id' => 0,
        'config' => [
          'label' => 'Related documents',
        ],
        'weight' => 0,
        'pid' => NULL,
      ],
    ];
    foreach ($urls as $url) {
      $document_link = [
        'item_type' => 'document_link',
        'id' => count($documents),
        'weight' => count($documents),
        'pid' => 0,
        'config' => [
          'label' => $this->randomString(),
          'value' => [
            'date' => '2024-02-06',
            'file_details' => array_map(function ($language) {
              return [
                'target_url' => '',
                'filetype' => '',
                'mimetype' => '',
                'filesize' => '',
                'disabled' => FALSE,
              ];
            }, DocumentLink::LANGUAGES),
          ],
        ],
      ];
      $document_link['config']['value']['file_details']['English']['target_url'] = $url;
      $document_link['config']['value']['file_details']['English']['filetype'] = 'pdf';
      $document_link['config']['value']['file_details']['English']['mimetype'] = 'application/pdf';
      $document_link['config']['value']['file_details']['English']['filesize'] = rand(100000, 100000000);
      $documents[] = $document_link;
    }
    return $documents;
  }

}
