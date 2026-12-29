<?php

namespace Drupal\Tests\ghi_plans\Unit;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\field\FieldConfigInterface;
use Drupal\ghi_plans\Entity\Plan;
use Drupal\ghi_plans\Form\PlanFormAlter;
use Drupal\Tests\hpc_api\Unit\ContainerUnitTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the plan-level revision selector and source-dependent visibility.
 */
#[Group('ghi_plans')]
class PlanFormAlterTest extends ContainerUnitTestBase {

  /**
   * Tests visibility conditions, defaults and explicit selections.
   */
  #[DataProvider('revisionSettingsProvider')]
  public function testRevisionSettings(string $source, ?string $prioritized_source, ?string $revision): void {
    $field = $this->createMock(FieldConfigInterface::class);
    $field->method('get')->with('default_value')->willReturn([['value' => 'auto']]);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with('base_object.plan.field_plan_gho_revision')->willReturn($field);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('field_config')->willReturn($storage);
    $request_stack = new RequestStack();
    $request_stack->push(new Request());
    $container = $this->createContainer();
    $container->set('entity_type.manager', $manager);
    $container->set('request_stack', $request_stack);
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    $plan = $this->createMock(Plan::class);
    $form = ['#entity' => $plan];
    $values = [
      'field_plan_data_source' => $source,
      'field_plan_prioritized_source' => $prioritized_source,
      'field_plan_gho_revision' => $revision,
    ];
    foreach ($values as $name => $value) {
      $form[$name] = [
        '#type' => 'container',
        '#disabled' => TRUE,
        'widget' => [
          '#type' => 'select',
          '#field_name' => $name,
          '#required' => $name === 'field_plan_gho_revision',
          '#default_value' => $value === NULL ? [] : [$value],
          '#options' => ['_none' => '- Select a value -'] + Plan::getGhoRevisionOptions(),
        ],
      ];
    }
    PlanFormAlter::formAlter($form, new FormState());

    $settings = $form['field_plan_gho_revision'];
    $this->assertSame('container', $settings['#type']);
    $this->assertArrayNotHasKey('#title', $settings);
    $this->assertArrayNotHasKey('#open', $settings);
    $this->assertSame([
      [':input[name="field_plan_data_source"]' => ['value' => 'gho']],
      'or',
      [':input[name="field_plan_prioritized_source"]' => ['value' => 'gho']],
    ], $settings['#states']['visible']);
    $this->assertArrayNotHasKey('#disabled', $settings);
    $this->assertArrayNotHasKey('_none', $settings['widget']['#options']);
    $this->assertSame($revision === NULL ? 'auto' : [$revision], $settings['widget']['#default_value']);
  }

  /**
   * Provides general/prioritized GHO sources and Country Module-only plans.
   */
  public static function revisionSettingsProvider(): array {
    return [
      'Country Module with missing revision' => ['plan', NULL, NULL],
      'Country Module explicit sources and revision' => ['plan', 'plan', 'PLO'],
      'Country Module with explicit Auto' => ['plan', NULL, 'auto'],
      'GHO general source' => ['gho', NULL, 'GHO'],
      'GHO prioritized override' => ['plan', 'gho', 'PLR'],
    ];
  }

}
