<?php

namespace Drupal\Tests\ghi_sections\Functional;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\Tests\ghi_base_objects\Traits\BaseObjectTestTrait;
use Drupal\Tests\ghi_base_objects\Traits\FieldTestTrait;
use Drupal\Tests\taxonomy\Traits\TaxonomyTestTrait;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the node wizard pages.
 */
#[Group('ghi_sections')]
class WizardTest extends BrowserTestBase {

  use BaseObjectTestTrait;
  use EntityReferenceFieldCreationTrait;
  use TaxonomyTestTrait;
  use FieldTestTrait;

  /**
   * Modules to enable.
   *
   * @var array
   */
  protected static $modules = [
    'ghi_sections',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setupContent();

    // Create a user with permission to view the actions administration pages.
    $this->drupalLogin($this->drupalCreateUser([
      'administer nodes',
      'bypass node access',
    ]));
  }

  /**
   * Tests the section wizard page.
   */
  public function testSectionWizard() {
    $this->drupalGet('/node/add/section/plan');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('No base objects available to create a section.');
    $this->assertSession()->pageTextNotContains('No teams found. You must import teams before sections can be created.');
    $this->assertSession()->pageTextContains('Create plan section');
    $this->assertSession()->fieldExists('Plan');
    $this->assertSession()->fieldNotExists('Section type');
    $this->assertSession()->fieldNotExists('Year');
    $this->assertSession()->buttonExists('Next');
  }

  /**
   * Tests Plan autocomplete integration and acceptance of a selected Plan.
   */
  public function testPlanSelector(): void {
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Response Plan', 'field_year' => 2027]);
    $country = $this->createBaseObject(['type' => 'country', 'name' => 'Country']);
    $this->drupalGet('/node/add/section');
    $autocomplete_path = $this->assertSession()->fieldExists('Plan')->getAttribute('data-autocomplete-path');
    $this->assertStringContainsString('/entity_reference_autocomplete/base_object/views/', $autocomplete_path);

    $this->drupalGet($autocomplete_path, ['query' => ['q' => '2027']]);
    $this->assertSession()->statusCodeEquals(200);
    $matches = json_decode($this->getSession()->getPage()->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertCount(1, $matches);
    $this->assertSame($plan->id(), EntityAutocomplete::extractEntityIdFromAutocompleteInput($matches[0]['value']));
    $this->drupalGet('/node/add/section');
    $this->submitForm(['base_object' => $matches[0]['value']], 'Next');
    $this->assertSession()->fieldExists('Tags');
    $this->assertSession()->pageTextNotContains('does not exist');

    // A forged reference must still be rejected by the View's Plan filter.
    $this->drupalGet('/node/add/section');
    $this->submitForm(['base_object' => $country->label() . ' (' . $country->id() . ')'], 'Next');
    $this->assertSession()->pageTextContains('does not exist');
  }

  /**
   * Tests creating a Section from a long regional Plan autocomplete value.
   */
  public function testCreateSectionWithLongPlanLabel(): void {
    $countries = [];
    foreach (['Central African Republic', 'Chad', 'Egypt', 'Ethiopia', 'Kenya', 'Libya', 'South Sudan', 'Uganda'] as $name) {
      $countries[] = $this->createBaseObject(['type' => 'country', 'name' => $name]);
    }
    $plan = $this->createBaseObject([
      'type' => 'plan',
      'name' => 'Sudan Emergency: Regional Refugee Response Plan 2027',
      'field_year' => 2027,
      'field_country' => array_map(static fn ($country) => ['target_id' => $country->id()], $countries),
    ]);

    $this->drupalGet('/node/add/section/plan');
    $autocomplete_path = $this->assertSession()->fieldExists('Plan')->getAttribute('data-autocomplete-path');
    $this->drupalGet($autocomplete_path, ['query' => ['q' => 'Sudan Emergency']]);
    $matches = json_decode($this->getSession()->getPage()->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertCount(1, $matches);
    $value = $matches[0]['value'];
    $this->assertGreaterThan(128, mb_strlen($value));
    foreach ($countries as $country) {
      $this->assertStringContainsString($country->label(), $value);
    }
    $this->assertSame($plan->id(), EntityAutocomplete::extractEntityIdFromAutocompleteInput($value));

    $this->drupalGet('/node/add/section/plan');
    $this->submitForm(['base_object' => $value], 'Next');
    $this->assertSession()->fieldExists('Tags');
    $this->assertFalse($this->assertSession()->fieldExists('Plan')->hasAttribute('maxlength'));
    $this->submitForm(['tags' => json_encode([['value' => 'Regional response']])], 'Next');
    $this->submitForm([], 'Next');
    $this->assertSession()->fieldValueEquals('Title', $plan->label());
    $this->submitForm([], 'Create section');
    $this->assertSession()->pageTextContains('Created Section for ' . $plan->label());

    $sections = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties([
      'type' => 'section',
      'field_base_object' => $plan->id(),
    ]);
    $this->assertCount(1, $sections);
    $section = reset($sections);
    $this->assertSame($plan->label(), $section->getTitle());
  }

  /**
   * Tests completing the shortened Plan workflow and saving its references.
   */
  public function testCreatePlanSection(): void {
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Response Plan', 'field_year' => 2027]);
    $tag = Term::create(['vid' => 'tags', 'name' => 'Response']);
    $tag->save();
    $teams = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties(['vid' => 'team']);
    $team = reset($teams);
    $user_team = Term::create(['vid' => 'team', 'name' => 'User team']);
    $user_team->save();
    $this->loggedInUser->set('field_team', $user_team->id())->save();

    $this->drupalGet('/node/add/section/plan');
    $this->submitForm(['base_object' => $plan->label() . ' (' . $plan->id() . ')'], 'Next');
    $this->submitForm(['tags' => json_encode([['value' => $tag->id(), 'entity_id' => $tag->id()]])], 'Next');
    $this->assertSession()->fieldExists('Team');
    $this->assertSession()->fieldValueEquals('Team', $user_team->id());
    $this->submitForm([], 'Next');
    $this->submitForm([], 'Back');
    $this->assertSession()->fieldValueEquals('Team', $user_team->id());

    // An explicit choice must survive navigation and take precedence on save.
    $this->submitForm(['team' => $team->id()], 'Next');
    $this->submitForm([], 'Back');
    $this->assertSession()->fieldValueEquals('Team', $team->id());
    $this->submitForm([], 'Next');
    $this->assertSession()->fieldValueEquals('Title', $plan->label());

    $this->submitForm(['title' => 'New Plan Section'], 'Create section');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Created Section for New Plan Section');
    $sections = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties([
      'type' => 'section',
      'field_base_object' => $plan->id(),
    ]);
    $this->assertCount(1, $sections);
    $section = reset($sections);
    $this->assertSame('New Plan Section', $section->getTitle());
    $this->assertEquals($team->id(), $section->get('field_team')->target_id);
    $this->assertEquals($tag->id(), $section->get('field_tags')->target_id);
    $this->assertFalse($section->isPublished());
  }

  /**
   * Tests existing name matches, deferred creation, and Back/Next navigation.
   */
  public function testCreateSectionTags(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $existing = Term::create(['vid' => 'tags', 'name' => 'Existing tag']);
    $existing->save();
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Response Plan', 'field_year' => 2027]);
    $input = json_encode([
      ['value' => 'Existing tag', 'label' => 'Existing tag'],
      ['value' => 'New section tag', 'label' => 'New section tag'],
      ['value' => 'Concurrent tag', 'label' => 'Concurrent tag'],
    ]);

    $this->drupalGet('/node/add/section/plan');
    $this->submitForm(['base_object' => $plan->label() . ' (' . $plan->id() . ')'], 'Next');
    $this->assertSession()->elementExists('css', 'input[name="tags"].tagify--autocreate');
    $this->assertSession()->pageTextNotContains('Search by name, short name, year, or country.');
    $this->assertSession()->pageTextContains('Select existing tags or enter new tags.');
    $this->submitForm(['tags' => $input], 'Next');
    $this->assertSession()->fieldExists('Team');
    $this->assertSession()->pageTextNotContains('Select existing tags or enter new tags.');
    $this->assertSession()->pageTextNotContains('Drag to re-order taxonomy terms.');
    $this->assertSame([], $storage->loadByProperties(['vid' => 'tags', 'name' => 'New section tag']));
    $this->assertSame([], $storage->loadByProperties(['vid' => 'tags', 'name' => 'Concurrent tag']));

    $this->submitForm([], 'Back');
    $this->assertSession()->fieldValueEquals('Tags', $input);
    $this->assertSession()->pageTextContains('Select existing tags or enter new tags.');
    $this->submitForm([], 'Next');
    // Another editor or an import can create a matching tag during the wizard.
    $concurrent = Term::create(['vid' => 'tags', 'name' => 'Concurrent tag']);
    $concurrent->save();
    $this->submitForm([], 'Next');
    $this->submitForm(['title' => 'Section with new tags'], 'Create section');
    $this->assertSession()->pageTextContains('Created Section for Section with new tags');

    $new_tags = $storage->loadByProperties(['vid' => 'tags', 'name' => 'New section tag']);
    $this->assertCount(1, $new_tags);
    $new_tag = reset($new_tags);
    $this->assertCount(1, $storage->loadByProperties(['vid' => 'tags', 'name' => 'Existing tag']));
    $this->assertCount(1, $storage->loadByProperties(['vid' => 'tags', 'name' => 'Concurrent tag']));
    $sections = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties([
      'type' => 'section',
      'field_base_object' => $plan->id(),
    ]);
    $this->assertCount(1, $sections);
    $section = reset($sections);
    $this->assertEquals([$existing->id(), $new_tag->id(), $concurrent->id()], array_column($section->get('field_tags')->getValue(), 'target_id'));
  }

  /**
   * Tests rejecting malformed input, invalid references, and invalid new names.
   */
  public function testInvalidSectionTags(): void {
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Response Plan', 'field_year' => 2027]);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $teams = $storage->loadByProperties(['vid' => 'team']);
    $team = reset($teams);
    $this->drupalGet('/node/add/section/plan');
    $this->submitForm(['base_object' => $plan->label() . ' (' . $plan->id() . ')'], 'Next');

    $inputs = [
      '{',
      '[1]',
      '[]',
      json_encode([['value' => ['invalid']]]),
      json_encode([['value' => '   ']]),
      json_encode([['entity_id' => 99999999]]),
      json_encode([['entity_id' => $team->id()]]),
      json_encode([['value' => str_repeat('a', 256)]]),
    ];
    foreach ($inputs as $input) {
      $this->submitForm(['tags' => $input], 'Next');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementExists('css', '[role="alert"]');
      $this->assertSession()->fieldNotExists('Team');
      $this->assertSession()->fieldExists('Tags');
    }
    $this->assertSame([], $storage->loadByProperties(['vid' => 'tags']));
  }

  /**
   * Tests the Global team fallback for users without an assigned team.
   */
  public function testGlobalTeamDefault(): void {
    $teams = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties([
      'vid' => 'team',
      'name' => 'Global team',
    ]);
    $global_team = reset($teams);
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Response Plan', 'field_year' => 2027]);
    $tag = Term::create(['vid' => 'tags', 'name' => 'Response']);
    $tag->save();

    $this->drupalGet('/node/add/section/plan');
    $this->submitForm(['base_object' => $plan->label() . ' (' . $plan->id() . ')'], 'Next');
    $this->submitForm(['tags' => json_encode([['value' => $tag->id(), 'entity_id' => $tag->id()]])], 'Next');
    $this->assertSession()->fieldValueEquals('Team', $global_team->id());
    $this->submitForm([], 'Next');
    $this->submitForm([], 'Back');
    $this->assertSession()->fieldValueEquals('Team', $global_team->id());

    // Leave a required choice when the Global team term is missing.
    $global_team->delete();
    $this->drupalGet('/node/add/section/plan');
    $this->submitForm(['base_object' => $plan->label() . ' (' . $plan->id() . ')'], 'Next');
    $this->submitForm(['tags' => json_encode([['value' => $tag->id(), 'entity_id' => $tag->id()]])], 'Next');
    $this->assertSession()->fieldValueEquals('Team', '');
  }

  /**
   * Tests that a Plan remains reserved even by an unpublished Section.
   */
  public function testExistingSection(): void {
    $plan = $this->createBaseObject(['type' => 'plan', 'name' => 'Reserved Plan', 'field_year' => 2027]);
    $this->drupalCreateNode([
      'type' => 'section',
      'title' => 'Existing Section',
      'status' => FALSE,
      'field_base_object' => $plan->id(),
    ]);
    $this->drupalGet('/node/add/section');
    $autocomplete_path = $this->assertSession()->fieldExists('Plan')->getAttribute('data-autocomplete-path');
    $this->drupalGet($autocomplete_path, ['query' => ['q' => 'Reserved']]);
    $matches = json_decode($this->getSession()->getPage()->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([], $matches);
    $this->drupalGet('/node/add/section');
    $this->submitForm(['base_object' => $plan->label() . ' (' . $plan->id() . ')'], 'Next');
    $this->assertSession()->pageTextContains('does not exist');
  }

  /**
   * Tests direct country selection, year selection, and duplicate protection.
   */
  public function testCountrySelector(): void {
    $user_team = Term::create(['vid' => 'team', 'name' => 'User country team']);
    $user_team->save();
    $this->loggedInUser->set('field_team', $user_team->id())->save();
    $country = $this->createBaseObject(['type' => 'country', 'name' => 'Alpha']);
    $this->createBaseObject(['type' => 'country', 'name' => 'Zambia']);
    $this->drupalCreateNode([
      'type' => 'section',
      'title' => 'Existing Country Section',
      'status' => FALSE,
      'field_base_object' => $country->id(),
      'field_year' => 2026,
    ]);
    $this->drupalGet('/node/add/section/country');
    $this->assertSession()->pageTextContains('Create country section');
    $this->assertSession()->fieldNotExists('Section type');
    $autocomplete_path = $this->assertSession()->fieldExists('Country')->getAttribute('data-autocomplete-path');
    $this->drupalGet($autocomplete_path, ['query' => ['q' => 'a']]);
    $matches = json_decode($this->getSession()->getPage()->getContent(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['Alpha', 'Zambia'], array_column($matches, 'label'));

    $this->drupalGet('/node/add/section/country');
    $this->submitForm(['base_object' => $matches[0]['value']], 'Next');
    $this->assertSession()->fieldExists('Year');
    $this->assertSession()->fieldNotExists('Tags');
    $this->submitForm(['year' => '2026'], 'Next');
    $this->assertSession()->pageTextContains('already exists');
    $this->submitForm(['year' => '2027'], 'Next');
    $this->assertSession()->fieldExists('Tags');
    $this->submitForm([], 'Back');
    $this->assertSession()->fieldExists('Year');
    $this->submitForm(['year' => '2027'], 'Next');
    $tag = Term::create(['vid' => 'tags', 'name' => 'Country response']);
    $tag->save();
    $this->submitForm(['tags' => json_encode([['value' => $tag->id(), 'entity_id' => $tag->id()]])], 'Next');
    $this->assertSession()->fieldValueEquals('Team', $user_team->id());
  }

  /**
   * Tests that the listing offers exactly the two Section creation actions.
   */
  public function testCreationActions(): void {
    $definitions = $this->container->get('plugin.manager.menu.local_action')->getDefinitions();
    $this->assertArrayNotHasKey('node.add_page', $definitions);
    foreach (['plan', 'country'] as $type) {
      $action = $definitions['ghi_sections.add_' . $type . '_section'];
      $this->assertSame('Add ' . $type . ' section', (string) $action['title']);
      $this->assertSame('ghi_sections.wizard.' . $type, $action['route_name']);
      $this->assertContains('system.admin_content', $action['appears_on']);
      $this->assertContains('view.content.page_sections', $action['appears_on']);
    }
  }

  /**
   * Tests filtering with valid selected-tag metadata exceeding 512 characters.
   */
  public function testLongExposedTagFilter(): void {
    $tags = [];
    $input = [];
    for ($i = 0; $i < 6; $i++) {
      $tag = Term::create(['vid' => 'tags', 'name' => 'Response topic ' . str_repeat('a', 60) . $i]);
      $tag->save();
      $tags[] = ['target_id' => $tag->id()];
      $input[] = ['value' => $tag->id(), 'entity_id' => $tag->id(), 'label' => $tag->label()];
    }
    $input = json_encode($input);
    $this->assertGreaterThan(512, mb_strlen($input));
    $this->drupalCreateNode(['type' => 'section', 'title' => 'Matching section', 'field_tags' => $tags]);
    $this->drupalCreateNode(['type' => 'section', 'title' => 'Unmatched section']);
    View::create([
      'id' => 'autocomplete_filter_test',
      'label' => 'Autocomplete filter test',
      'base_table' => 'node_field_data',
      'base_field' => 'nid',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => [
            'access' => ['type' => 'none'],
            'pager' => ['type' => 'none'],
            'fields' => [
              'title' => [
                'id' => 'title',
                'table' => 'node_field_data',
                'field' => 'title',
                'plugin_id' => 'field',
                'entity_type' => 'node',
                'entity_field' => 'title',
              ],
            ],
            'filters' => [
              'tags' => [
                'id' => 'field_tags_target_id',
                'table' => 'node__field_tags',
                'field' => 'field_tags_target_id',
                'plugin_id' => 'taxonomy_index_tid',
                'operator' => 'or',
                'value' => [],
                'exposed' => TRUE,
                'expose' => ['identifier' => 'tags', 'label' => 'Tags', 'multiple' => TRUE],
                'type' => 'textfield',
                'vid' => 'tags',
              ],
            ],
          ],
        ],
        'page' => [
          'id' => 'page',
          'display_plugin' => 'page',
          'display_options' => ['path' => 'autocomplete-filter-test'],
        ],
      ],
    ])->save();
    $this->container->get('router.builder')->rebuild();
    $this->drupalGet('/autocomplete-filter-test');
    $this->assertSession()->pageTextContains('Unmatched section');
    $this->submitForm(['tags' => $input], 'Apply');
    $this->assertSession()->pageTextContains('Matching section');
    $this->assertSession()->pageTextNotContains('Unmatched section');
    $this->assertSession()->pageTextNotContains('cannot be longer');
  }

  /**
   * Tests editing and reopening multiple selected tags with the new widget.
   */
  public function testTagifyEditRoundTrip(): void {
    $first = Term::create(['vid' => 'tags', 'name' => 'Food, "health"']);
    $first->save();
    $second = Term::create(['vid' => 'tags', 'name' => 'Protection']);
    $second->save();
    $node = Node::create([
      'type' => 'section',
      'title' => 'Tagify edit verification',
      'field_tags' => [['target_id' => $first->id()]],
    ]);
    $node->save();
    $this->drupalGet($node->toUrl('edit-form'));
    $input = $this->assertSession()->elementExists('css', 'input[name="field_tags"]');
    $settings = json_decode($input->getAttribute('data-ghi-tagify'), TRUE);
    $this->assertTrue($settings['multiple']);
    $this->assertSame('Food, "health"', $settings['items'][0]['title']);
    $this->submitForm([
      'field_tags' => json_encode([
        ['entity_id' => $second->id(), 'value' => $second->id()],
        ['entity_id' => $first->id(), 'value' => $first->id()],
      ]),
    ], 'Save');
    $this->assertSession()->pageTextNotContains('error has been found');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    $saved = $storage->load($node->id());
    $this->assertEquals([$second->id(), $first->id()], array_column($saved->get('field_tags')->getValue(), 'target_id'));
    $this->drupalGet($saved->toUrl('edit-form'));
    $input = $this->assertSession()->elementExists('css', 'input[name="field_tags"]');
    $settings = json_decode($input->getAttribute('data-ghi-tagify'), TRUE);
    $this->assertEquals([$second->id(), $first->id()], array_column($settings['items'], 'entity_id'));
  }

  /**
   * Setup content types and content for these tests.
   */
  private function setupContent() {
    $this->createBaseObjectType([
      'id' => 'plan',
      'label' => 'Plan',
      'field_year' => 'Year',
      'field_short_name' => ['type' => 'string', 'label' => 'Short name'],
    ]);
    $this->createBaseObjectType(['id' => 'country', 'label' => 'Country']);
    $this->createEntityReferenceField('base_object', 'plan', 'field_country', 'Countries', 'base_object', 'default', ['target_bundles' => ['country']], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $this->drupalCreateContentType([
      'type' => 'section',
      'name' => 'Section',
    ]);

    $handler_settings = [
      'target_bundles' => ['plan', 'country'],
    ];
    $this->createEntityReferenceField('node', 'section', 'field_base_object', 'Base object', 'base_object', 'default', $handler_settings);
    $this->createField('node', 'section', 'integer', 'field_year', 'Year');
    View::create(Yaml::decode(file_get_contents(DRUPAL_ROOT . '/../config/views.view.plan_autocomplete.yml')))->save();

    // Create team vocabulary and fields.
    Vocabulary::create([
      'vid' => 'team',
      'name' => 'Team',
    ])->save();
    $handler_settings = [
      'target_bundles' => [
        'team' => 'team',
      ],
    ];
    $this->createEntityReferenceField('node', 'section', 'field_team', 'Team', 'taxonomy_term', 'default', $handler_settings);
    $this->createEntityReferenceField('user', 'user', 'field_team', 'Team', 'taxonomy_term', 'default', $handler_settings);
    Term::create([
      'name' => $this->randomMachineName(),
      'vid' => 'team',
    ])->save();
    Term::create(['name' => 'Global team', 'vid' => 'team'])->save();

    // Setup vocabulary.
    Vocabulary::create([
      'vid' => 'tags',
      'name' => 'Tags',
    ])->save();
    $handler_settings = [
      'target_bundles' => [
        'tags' => 'tags',
      ],
      'auto_create' => TRUE,
    ];
    $this->createEntityReferenceField('node', 'section', 'field_tags', 'Tags', 'taxonomy_term', 'default', $handler_settings, FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);
    $display = $this->container->get('entity_display.repository')->getFormDisplay('node', 'section');
    $display->setComponent('field_tags', ['type' => 'tagify_entity_reference_autocomplete_widget']);
    $display->save();
  }

}
