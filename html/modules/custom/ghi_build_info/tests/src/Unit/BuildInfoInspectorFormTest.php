<?php

namespace Drupal\Tests\ghi_build_info\Unit;

use Drupal\Component\DependencyInjection\ReverseContainer;
use Drupal\Core\Form\FormState;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\ghi_build_info\ActivityInfo\SnapshotCompiler;
use Drupal\ghi_build_info\BuildInfoManager;
use Drupal\ghi_build_info\BuildInfoProviderInterface;
use Drupal\ghi_build_info\Form\BuildInfoInspectorForm;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DependencyInjection\Container;

/**
 * Tests dependent selector changes without persisting any configuration.
 */
#[Group('ghi_build_info')]
class BuildInfoInspectorFormTest extends UnitTestCase {

  /**
   * Tests service restoration after Drupal caches the rebuilt form object.
   */
  public function testCachedFormRestoresManager(): void {
    $provider = $this->createMock(BuildInfoProviderInterface::class);
    $provider->method('getId')->willReturn('activityinfo');
    $provider->method('label')->willReturn(new TranslatableMarkup('ActivityInfo', [], [], $this->getStringTranslationStub()));
    $provider->method('getSources')->willReturn([]);
    $manager = new BuildInfoManager();
    $manager->addProvider($provider);
    $container = new Container();
    $container->set('ghi_build_info.manager', $manager);
    $container->set('string_translation', $this->getStringTranslationStub());
    $container->set(ReverseContainer::class, new ReverseContainer($container));
    \Drupal::setContainer($container);
    $form = new BuildInfoInspectorForm($manager);
    $form->buildForm([], new FormState());
    $restored = unserialize(serialize($form));
    $built = $restored->buildForm([], new FormState());
    $this->assertArrayHasKey('activityinfo', $built['provider']['#options']);
    $this->assertSame('', $built['source_id']['#default_value']);
  }

  /**
   * Tests that a provider switch cannot reuse an ActivityInfo source as a plan.
   */
  public function testProviderSwitchResetsDependentValues(): void {
    $manager = new BuildInfoManager();
    foreach (['activityinfo', 'legacy'] as $id) {
      $provider = $this->createMock(BuildInfoProviderInterface::class);
      $provider->method('getId')->willReturn($id);
      $provider->method('label')->willReturn(new TranslatableMarkup('Test provider'));
      $provider->method('getSources')->willReturn([]);
      $provider->expects($this->never())->method('getCatalog');
      $manager->addProvider($provider);
    }
    $form = new BuildInfoInspectorForm($manager);
    $form->setStringTranslation($this->getStringTranslationStub());
    $state = (new FormState())->set('selected_provider', 'activityinfo')->setValues([
      'provider' => 'legacy',
      'source_id' => 'test-database',
      'definition_id' => 'stale-definition',
      'context_id' => 'stale-context',
    ]);
    $state->setUserInput($state->getValues());
    $built = $form->buildForm([], $state);
    $this->assertSame('number', $built['source_id']['#type']);
    $this->assertSame('', $built['source_id']['#default_value']);
    $this->assertArrayNotHasKey('source_id', $state->getUserInput());
    $this->assertNull($state->getValue('definition_id'));
  }

  /**
   * Tests stale context reset and source details excluded from the main view.
   */
  public function testDefinitionSwitchClearsStaleContext(): void {
    $module = json_decode(file_get_contents(__DIR__ . '/../../fixtures/activityinfo-source.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $module['tables']['metricModels']['rows'][0]['METRIC_CCODES_CALCRLV'] = '|7.2A.INN|';
    $catalog = (new SnapshotCompiler())->compile($module, '2026-12-16T12:00:00Z');
    $provider = $this->createMock(BuildInfoProviderInterface::class);
    $provider->method('getId')->willReturn('activityinfo');
    $provider->method('label')->willReturn(new TranslatableMarkup('ActivityInfo', [], [], $this->getStringTranslationStub()));
    $provider->method('getSources')->willReturn(['test-database' => 'Synthetic module']);
    $provider->method('getCatalog')->willReturn($catalog);
    $manager = new BuildInfoManager();
    $manager->addProvider($provider);
    $form = new BuildInfoInspectorForm($manager);
    $form->setStringTranslation($this->getStringTranslationStub());
    $state = (new FormState())->setValues([
      'provider' => 'activityinfo',
      'source_id' => 'test-database',
      'definition_id' => array_key_first($catalog->getDefinitions()),
      'context_id' => 'stale-context',
    ]);
    $state->setUserInput($state->getValues());
    $built = $form->buildForm([], $state);
    $this->assertSame(array_key_first($catalog->getContexts()), $built['context_id']['#value']);
    $this->assertArrayNotHasKey('context_id', $state->getUserInput());
    $this->assertArrayNotHasKey('preview_field', $built);
    $this->assertFalse($built['debug']['#open']);
    $this->assertStringContainsString('metric_model', $built['debug']['data']['text']['#plain_text']);
    unset($built['debug']);
    $this->assertStringNotContainsString('AMOUNT_INN', json_encode($built, JSON_THROW_ON_ERROR));
    $this->assertSame(0, $built['#cache']['max-age']);
    $this->assertSame('submit', $built['actions']['submit']['#type']);
    $form->submitForm($built, $state);
    $this->assertTrue($state->isRebuilding());
  }

}
