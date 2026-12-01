<?php

namespace Drupal\Tests\ghi_user\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RedirectDestination;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Url;
use Drupal\ghi_user\LogoutRedirect;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests return destinations in the account menu.
 */
#[Group('ghi_user')]
class AccountMenuTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    require_once __DIR__ . '/../../../ghi_user.module';
  }

  /**
   * Tests that login destinations do not depend on anonymous page access.
   */
  #[DataProvider('loginDestinationProvider')]
  public function testLoginDestination(array $request_query, string $expected): void {
    $request_stack = new RequestStack();
    $request_stack->push(Request::create('/article/unpublished', 'GET', $request_query));
    $generator = $this->createMock(UrlGeneratorInterface::class);
    $generator->method('generateFromRoute')->willReturn('/article/unpublished');
    $container = new ContainerBuilder();
    $container->set('request_stack', $request_stack);
    $container->set('renderer', $this->createMock(RendererInterface::class));
    $container->set('redirect.destination', new RedirectDestination($request_stack, $generator));
    $logout_redirect = $this->createMock(LogoutRedirect::class);
    $logout_redirect->expects($this->never())->method('getRedirectUrl');
    $container->set('ghi_user.logout_redirect', $logout_redirect);
    \Drupal::setContainer($container);

    $url = Url::fromRoute('user.login', [], ['query' => ['existing' => 'value']]);
    $variables = [
      'items' => ['user.logout' => ['url' => $url]],
      '#cache' => ['contexts' => ['languages:language_interface']],
    ];
    ghi_user_preprocess_menu($variables, 'menu__account');

    $this->assertSame(['destination' => $expected, 'existing' => 'value'], $url->getOption('query'));
    $this->assertContains('languages:language_interface', $variables['#cache']['contexts']);
    $this->assertContains('url.path', $variables['#cache']['contexts']);
    $this->assertContains('url.query_args', $variables['#cache']['contexts']);
  }

  /**
   * Provides local and untrusted requested destinations.
   */
  public static function loginDestinationProvider(): array {
    return [
      'unpublished article' => [[], '/article/unpublished'],
      'explicit destination' => [['destination' => '/article/other?page=2'], '/article/other?page=2'],
      'external destination' => [['destination' => 'https://example.com/'], '/'],
      'protocol-relative destination' => [['destination' => '//example.com/'], '/'],
    ];
  }

  /**
   * Tests that logout retains its anonymous-access-aware destination policy.
   */
  #[DataProvider('logoutDestinationProvider')]
  public function testLogoutDestination(?string $destination): void {
    $redirect_url = NULL;
    if ($destination !== NULL) {
      $redirect_url = $this->createMock(Url::class);
      $redirect_url->method('toString')->willReturn($destination);
    }
    $logout_redirect = $this->createMock(LogoutRedirect::class);
    $logout_redirect->expects($this->once())->method('getRedirectUrl')->willReturn($redirect_url);
    $request_stack = new RequestStack();
    $request = Request::create('/article/unpublished');
    $request_stack->push($request);
    $renderer = $this->createMock(RendererInterface::class);
    $renderer->expects($this->once())->method('addCacheableDependency')->with($this->anything(), $request);
    $container = new ContainerBuilder();
    $container->set('ghi_user.logout_redirect', $logout_redirect);
    $container->set('request_stack', $request_stack);
    $container->set('renderer', $renderer);
    \Drupal::setContainer($container);

    $url = Url::fromRoute('user.logout', [], ['query' => ['token' => 'logout-token']]);
    $variables = ['items' => ['user.logout' => ['url' => $url]]];
    ghi_user_preprocess_menu($variables, 'menu__account');

    $expected_query = ['token' => 'logout-token'];
    if ($destination !== NULL) {
      $expected_query['destination'] = $destination;
    }
    $this->assertSame($expected_query, $url->getOption('query'));
  }

  /**
   * Provides destinations allowed by the existing logout policy.
   */
  public static function logoutDestinationProvider(): array {
    return [
      'no publicly accessible destination' => [NULL],
      'publicly accessible destination' => ['/glossary'],
    ];
  }

}
