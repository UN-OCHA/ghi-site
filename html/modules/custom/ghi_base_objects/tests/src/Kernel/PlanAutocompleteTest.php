<?php

namespace Drupal\Tests\ghi_base_objects\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\ghi_base_objects\Traits\BaseObjectTestTrait;
use Drupal\user\Entity\User;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the exported Plan autocomplete View through the selection handler.
 */
#[Group('ghi_base_objects')]
class PlanAutocompleteTest extends KernelTestBase {

  use BaseObjectTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'views',
    'migrate',
    'ghi_base_objects',
    'ghi_form_elements',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('base_object');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'node']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $account = User::create(['name' => 'admin', 'status' => 1]);
    $account->save();
    $this->container->get('current_user')->setAccount($account);

    $this->createBaseObjectType(['id' => 'country', 'label' => 'Country']);
    $this->createBaseObjectType([
      'id' => 'plan',
      'label' => 'Plan',
      'field_year' => 'Year',
      'field_short_name' => ['type' => 'string', 'label' => 'Short name'],
    ]);
    $this->createEntityReferenceField('base_object', 'plan', 'field_country', 'Countries', 'base_object', 'default', ['target_bundles' => ['country']]);
    FieldStorageConfig::loadByName('base_object', 'field_country')->setCardinality(-1)->save();
    NodeType::create(['type' => 'section', 'name' => 'Section'])->save();
    $this->createEntityReferenceField('node', 'section', 'field_base_object', 'Base object', 'base_object', 'default', ['target_bundles' => ['plan']]);

    $config = Yaml::decode(file_get_contents($this->root . '/../config/views.view.plan_autocomplete.yml'));
    $view = View::create($config);
    $view->save();
    $executable = $view->getExecutable();
    $executable->setDisplay('entity_reference');
    $this->assertSame([], $executable->validate());
  }

  /**
   * Tests ordering before the result limit, including multi-country Plans.
   */
  public function testLatestPlansFirst(): void {
    $countries = [
      $this->createBaseObject(['type' => 'country', 'name' => 'Afghanistan']),
      $this->createBaseObject(['type' => 'country', 'name' => 'Pakistan']),
    ];
    $country_ids = array_map(fn ($country) => $country->id(), $countries);
    // Import order and creation dates must not determine the Plan order.
    $values = [
      'type' => 'plan',
      'field_year' => 2027,
      'field_country' => $country_ids,
      'created' => 1,
    ];
    $beta = $this->createBaseObject(['name' => 'Shared operation Beta'] + $values);
    $alpha = $this->createBaseObject(['name' => 'Shared operation Alpha'] + $values);
    $duplicate = $this->createBaseObject(['name' => 'Shared operation Alpha', 'field_country' => []] + $values);
    $older_ids = [];
    foreach (range(2013, 2026) as $year) {
      $older_ids[] = $this->createBaseObject([
        'type' => 'plan',
        'name' => 'Shared operation',
        'field_year' => $year,
        'field_country' => $country_ids,
      ])->id();
    }

    $matches = $this->getMatches('Shared operation');
    $ids = array_map(fn ($match) => EntityAutocomplete::extractEntityIdFromAutocompleteInput($match['value']), $matches);
    $this->assertCount(10, $ids);
    $this->assertSame(array_merge([$alpha->id(), $duplicate->id(), $beta->id()], array_slice(array_reverse($older_ids), 0, 7)), $ids);
  }

  /**
   * Tests searchable metadata, suggestion labels, and reference validation.
   */
  public function testSearchFieldsAndValidation(): void {
    $country = $this->createBaseObject(['type' => 'country', 'name' => 'Afghanistan']);
    $other_country = $this->createBaseObject(['type' => 'country', 'name' => 'Pakistan']);
    $plan = $this->createBaseObject([
      'type' => 'plan',
      'name' => 'Regional response <script>alert(1)</script>',
      'field_short_name' => 'Regional appeal',
      'field_year' => 2027,
      'field_country' => [$country->id(), $other_country->id()],
    ]);

    $searches = [
      'Regional response',
      'Regional appeal',
      '2027',
      'Afghanistan',
      'Pakistan',
      'Afghanistan 2027',
      '2027 Regional Afghanistan',
      'appeal 2027 Pakistan',
      'Afghanistan Pakistan 2027',
      "  Pakistan\t2027  Afghanistan ",
    ];
    foreach ($searches as $search) {
      $matches = $this->getMatches($search);
      $this->assertCount(1, $matches, $search);
      $this->assertSame($plan->id(), EntityAutocomplete::extractEntityIdFromAutocompleteInput($matches[0]['value']));
      $this->assertStringContainsString('2027', (string) $matches[0]['label']);
      $this->assertStringContainsString('Afghanistan, Pakistan', (string) $matches[0]['label']);
      $this->assertStringContainsString('Year: 2027', strip_tags((string) $matches[0]['label']));
      $this->assertStringContainsString('Countries: Afghanistan, Pakistan', strip_tags((string) $matches[0]['label']));
      $this->assertStringNotContainsString('<script>', (string) $matches[0]['label']);
    }
    $this->assertSame([], $this->getMatches('No matching Plan'));
    $this->assertSame([], $this->getMatches('Afghanistan 2026'));
    $this->assertSame([], $this->getMatches('2027 missingword'));

    $plan->set('name', 'Regional response 2027')->save();
    $matches = $this->getMatches('Regional response');
    $this->assertSame(1, substr_count((string) $matches[0]['label'], '2027'));
    $this->assertStringNotContainsString('Year:', strip_tags((string) $matches[0]['label']));

    $handler = $this->container->get('plugin.manager.entity_reference_selection')->getInstance([
      'target_type' => 'base_object',
      'handler' => 'views',
    ] + $this->getSelectionSettings());
    $valid_ids = $handler->validateReferenceableEntities([$plan->id(), $country->id()]);
    $this->assertEquals([$plan->id()], array_values($valid_ids));

    $this->container->get('current_user')->setAccount(User::getAnonymousUser());
    $this->assertSame([], $this->getMatches('2027'));
    $this->assertSame([], $handler->validateReferenceableEntities([$plan->id()]));
  }

  /**
   * Word matching also works without grouping and preserves match operators.
   */
  public function testUngroupedWordMatching(): void {
    $view = View::load('plan_autocomplete');
    $displays = $view->get('display');
    $displays['default']['display_options']['group_by'] = FALSE;
    $view->set('display', $displays)->save();
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Regional response', 'field_year' => 2026]);
    $this->createBaseObject(['type' => 'plan', 'name' => 'Regional response', 'field_year' => 2025]);
    $matches = $this->getMatches('2026 Regional');
    $this->assertCount(1, $matches);
    $this->assertSame($plan->id(), EntityAutocomplete::extractEntityIdFromAutocompleteInput($matches[0]['value']));
    $handler = $this->container->get('plugin.manager.entity_reference_selection')->getInstance([
      'target_type' => 'base_object',
      'handler' => 'views',
    ] + $this->getSelectionSettings());
    $this->assertSame([], $handler->getReferenceableEntities('Regional 2026', 'STARTS_WITH'));
    $this->assertCount(2, $handler->getReferenceableEntities('Regional response', '=')['plan']);
  }

  /**
   * Tests that published and unpublished Sections reserve their Plans.
   */
  public function testAvailableForSection(): void {
    $reserved_ids = [];
    foreach ([TRUE, FALSE] as $published) {
      $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Reserved Plan', 'field_year' => 2028]);
      Node::create([
        'type' => 'section',
        'title' => 'Existing Section',
        'status' => $published,
        'field_base_object' => $plan->id(),
      ])->save();
      $reserved_ids[] = $plan->id();
    }
    $available = $this->createBaseObject(['type' => 'plan', 'name' => 'Available Plan', 'field_year' => 2027]);
    $matches = $this->getMatches('Plan', 'available_for_section');
    $this->assertCount(1, $matches);
    $this->assertSame($available->id(), EntityAutocomplete::extractEntityIdFromAutocompleteInput($matches[0]['value']));

    $handler = $this->container->get('plugin.manager.entity_reference_selection')->getInstance([
      'target_type' => 'base_object',
      'handler' => 'views',
    ] + $this->getSelectionSettings('available_for_section'));
    $valid_ids = $handler->validateReferenceableEntities(array_merge($reserved_ids, [$available->id()]));
    $this->assertEquals([$available->id()], array_values($valid_ids));
    $this->assertCount(3, $this->getMatches('Plan'));
  }

  /**
   * Gets autocomplete suggestions using the site's matcher service.
   *
   * @param string $search
   *   The search text.
   * @param string $display
   *   The View display to use.
   *
   * @return array
   *   The autocomplete suggestions.
   */
  private function getMatches(string $search, string $display = 'entity_reference'): array {
    return $this->container->get('entity.autocomplete_matcher')->getMatches('base_object', 'views', $this->getSelectionSettings($display), $search);
  }

  /**
   * Gets the settings used to select Plans through the View.
   *
   * @param string $display
   *   The View display to use.
   *
   * @return array
   *   The selection settings.
   */
  private function getSelectionSettings(string $display = 'entity_reference'): array {
    return [
      'view' => [
        'view_name' => 'plan_autocomplete',
        'display_name' => $display,
        'arguments' => [],
      ],
    ];
  }

}
