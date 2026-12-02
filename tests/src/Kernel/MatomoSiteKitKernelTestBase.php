<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base of the kernel tests, with a configured site and no network access.
 */
abstract class MatomoSiteKitKernelTestBase extends KernelTestBase {

  use ContentTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'filter',
    'matomo_site_kit',
    'node',
    'path_alias',
    'system',
    'taxonomy',
    'text',
    'user',
  ];

  /**
   * Answers of the fake Matomo instance.
   */
  protected MockHandler $matomo;

  /**
   * Requests received by the fake Matomo instance.
   */
  protected array $matomoRequests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'user', 'matomo_site_kit']);
    $this->config('system.site')->set('page.front', '/user/login')->save();

    // User 1 bypasses every access check and must not be used by accident.
    $this->createUser();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();

    $this->matomo = new MockHandler();
    $stack = HandlerStack::create($this->matomo);
    $stack->push(Middleware::history($this->matomoRequests));
    $this->container->set('http_client', new Client(['handler' => $stack]));

    $this->configure([]);
  }

  /**
   * Saves settings on top of a working configuration.
   */
  protected function configure(array $settings): void {
    $config = $this->config('matomo_site_kit.settings');
    $settings += [
      'host' => 'https://matomo.example.com',
      'site_id' => 3,
      'container_id' => 'abcd1234',
    ];
    foreach ($settings as $key => $value) {
      $config->set($key, $value);
    }
    $config->save();
  }

  /**
   * Requests a page.
   */
  protected function request(string $path, array $headers = []): Response {
    $request = Request::create($path);
    $request->headers->add($headers);
    return $this->handle($request);
  }

  /**
   * Handles a request as the only one, without the one of the test itself.
   */
  protected function handle(Request $request): Response {
    $request_stack = $this->container->get('request_stack');
    $requests = [];
    while ($test_request = $request_stack->pop()) {
      $requests[] = $test_request;
    }
    try {
      return $this->container->get('http_kernel')->handle($request);
    }
    finally {
      // Drupal leaves its request in the stack.
      while ($request_stack->pop());
      array_map($request_stack->push(...), array_reverse($requests));
    }
  }

  /**
   * Runs what was postponed until the end of the request.
   */
  protected function runShutdownFunctions(): void {
    $functions = &drupal_register_shutdown_function();
    foreach ($functions as $function) {
      if ($function['callback'] instanceof \Closure) {
        $function['callback']();
      }
    }
    $functions = [];
  }

  /**
   * Parameters of the requests received by the fake Matomo instance.
   */
  protected function matomoParameters(): array {
    return array_map(static function (array $transaction): array {
      parse_str((string) $transaction['request']->getBody(), $parameters);
      return $parameters + ['user_agent' => $transaction['request']->getHeaderLine('User-Agent')];
    }, $this->matomoRequests);
  }

  /**
   * The inline script of the module on a page, an empty string if none.
   */
  protected function snippet(string $path): string {
    preg_match('#<script>((?:var _paq|window\.(?:_mtm|dataLayer))=.*?)</script>#s', (string) $this->request($path)->getContent(), $matches);
    return $matches[1] ?? '';
  }

  /**
   * The settings passed to JavaScript on a page.
   */
  protected function drupalSettings(string $path): array {
    preg_match('#<script type="application/json" data-drupal-selector="drupal-settings-json">(.*?)</script>#s', (string) $this->request($path)->getContent(), $matches);
    return json_decode($matches[1] ?? '{}', TRUE)['matomoSiteKit'] ?? [];
  }

  /**
   * The page context pushed on a page.
   */
  protected function pageContext(string $path): array {
    preg_match_all('/window\._mtm\.push\((\{"page_type".*?\})\);/', $this->snippet($path), $matches);
    $this->assertCount(1, $matches[1], "The page context is pushed once on $path.");
    return json_decode($matches[1][0], TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
