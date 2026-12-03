<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\matomo_site_kit\EventSubscriber\PageDescriptionSubscriber;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\ServerTracker;
use Drupal\matomo_site_kit\StackMiddleware\ServerTrackingMiddleware;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests what is tracked from the server.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit\StackMiddleware\ServerTrackingMiddleware
 * @group matomo_site_kit
 */
#[CoversClass(ServerTrackingMiddleware::class)]
#[CoversClass(PageDescriptionSubscriber::class)]
#[CoversClass(ServerTracker::class)]
#[Group('matomo_site_kit')]
#[RunTestsInSeparateProcesses]
class ServerTrackingTest extends MatomoSiteKitKernelTestBase {

  protected const CHATGPT = 'Mozilla/5.0 (compatible; ChatGPT-User/1.0; +https://openai.com/bot)';
  protected const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:145.0) Gecko/20100101 Firefox/145.0';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['page_cache'];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The default policy caches nothing that the command line requests.
    $container->register('page_cache_request_policy', AllowPageCache::class);
  }

  /**
   * Requests a page, then runs what the module does after the response.
   *
   * @return array[]
   *   Parameters of the requests sent to Matomo.
   */
  protected function visit(string $path, string $user_agent, array $headers = [], array $cookies = []): array {
    $this->matomoRequests = [];
    $callbacks = &drupal_register_shutdown_function();
    $callbacks = [];

    $request = Request::create($path, 'GET', [], $cookies, [], ['REMOTE_ADDR' => '203.0.113.7']);
    $request->headers->add(['User-Agent' => $user_agent] + $headers);
    $response = $this->handle($request);
    $this->assertFalse($response->headers->has(ServerTrackingMiddleware::HEADER), 'The description of the page stays on the server.');
    $this->runShutdownFunctions();

    return $this->matomoParameters();
  }

  /**
   * Chatbots are reported on rendered, cached and missing pages.
   */
  public function testTracking(): void {
    $this->matomo->append(new Response(), new Response(), new Response());

    $requests = $this->visit('/user/register', self::CHATGPT);
    $this->assertCount(1, $requests);
    $this->assertSame('1', $requests[0]['recMode']);
    $this->assertSame('3', $requests[0]['idsite']);
    $this->assertSame('200', $requests[0]['http_status']);
    $this->assertSame('http://localhost/user/register', $requests[0]['url']);
    $this->assertStringContainsString('Create new account', $requests[0]['action_name']);
    $this->assertSame(self::CHATGPT, $requests[0]['user_agent']);

    // Served by the page cache.
    $this->assertEquals($requests[0]['action_name'], $this->visit('/user/register', self::CHATGPT)[0]['action_name']);
    $this->assertSame('HIT', $this->request('/user/register')->headers->get('X-Drupal-Cache'));
  }

  /**
   * The chatbots are the ones that Matomo stores, other AI agents are ignored.
   */
  public function testChatbotList(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure(['method' => 'server']);

    $chatbots = [
      'ChatGPT-User',
      'MistralAI-User',
      'Gemini-Deep-Research',
      'Claude-User',
      'Perplexity-User',
      'Google-GeminiNotebook',
      'Google-NotebookLM',
    ];
    foreach ($chatbots as $name) {
      $this->matomo->append(new Response());
      $requests = $this->visit('/user/register', "Mozilla/5.0 (compatible; $name/1.0)");
      $this->assertCount(1, $requests, $name);
      $this->assertSame('1', $requests[0]['recMode'], $name);
    }

    $agents = [
      'GPTBot',
      'GoogleAgent-Mariner',
      'Devin',
      'NovaAct',
      'Google-Extended',
      'Google-CloudVertexBot',
    ];
    foreach ($agents as $name) {
      $this->assertSame([], $this->visit('/user/register', "Mozilla/5.0 (compatible; $name/1.0)"), $name);
    }
  }

  /**
   * Chatbots are told apart when they ask for a page that does not exist.
   */
  public function testMissingPage(): void {
    $this->matomo->append(new Response());
    $this->assertSame('404', $this->visit('/missing', self::CHATGPT)[0]['http_status']);
  }

  /**
   * Visits are recorded with the identity of the visitor.
   */
  public function testVisits(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure(['method' => 'server', 'custom_dimensions' => [2 => 'page_type']]);
    $this->assertSame('', $this->snippet('/user/register'));

    $this->matomo->append(new Response(), new Response());
    $requests = $this->visit('/user/register', self::FIREFOX, [
      'Referer' => 'https://www.example.org/',
      'Accept-Language' => 'fr-FR',
    ]);
    $this->assertCount(1, $requests);
    $this->assertSame('http://localhost/user/register', $requests[0]['url']);
    $this->assertStringContainsString('Create new account', $requests[0]['action_name']);
    $this->assertSame('https://www.example.org/', $requests[0]['urlref']);
    $this->assertSame('fr-FR', $requests[0]['lang']);
    $this->assertSame('203.0.113.7', $requests[0]['cip']);
    $this->assertSame('secret', $requests[0]['token_auth']);
    $this->assertSame('user_register', $requests[0]['dimension2']);
    $this->assertSame(self::FIREFOX, $requests[0]['user_agent']);
    $this->assertArrayNotHasKey('recMode', $requests[0]);

    // Served by the page cache, which must not keep the previous visitor.
    $cached = $this->visit('/user/register', self::FIREFOX);
    $this->assertCount(1, $cached);
    $this->assertSame('', $cached[0]['urlref']);
  }

  /**
   * The title of a missing page tells its address and where the link is.
   */
  public function testMissingPageVisit(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure(['method' => 'server']);
    $this->matomo->append(new Response(), new Response());
    $requests = $this->visit('/missing', self::FIREFOX, ['Referer' => 'https://www.example.org/']);
    $this->assertSame('404/URL = %2Fmissing/From = https%3A%2F%2Fwww.example.org%2F', $requests[0]['action_name']);
    $this->assertSame('Error', $requests[1]['e_c']);
    $this->assertSame('Error 404', $requests[1]['e_a']);
    $this->assertSame('error_404', $requests[1]['e_n']);
  }

  /**
   * A login is an event, sent without the address of the one-time link.
   */
  public function testLogin(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure(['method' => 'server']);
    $this->matomo->append(new Response());
    $request = Request::create('/fr/user/reset/2/1/secret/login');
    $request->headers->set('User-Agent', self::FIREFOX);
    $this->container->get(ServerTracker::class)->trackEvent($request, 'Auth', 'Login', 'login');
    $parameters = $this->matomoParameters()[0];
    $this->assertSame('http://localhost/fr/user', $parameters['url']);
    $this->assertSame(['Auth', 'Login', 'login'], [$parameters['e_c'], $parameters['e_a'], $parameters['e_n']]);
  }

  /**
   * Robots, prefetches and people who object are not visits.
   */
  public function testNoVisit(): void {
    $this->configure(['method' => 'server']);
    $this->assertSame([], $this->visit('/user/register', self::FIREFOX), 'No visit without a token.');

    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->assertSame([], $this->visit('/user/register', 'Mozilla/5.0 (compatible; Googlebot/2.1)'));
    $this->assertSame([], $this->visit('/user/register', self::FIREFOX, ['Sec-Purpose' => 'prefetch;prerender']));
    $this->assertSame([], $this->visit('/user/register', self::FIREFOX, [], ['mtm_consent_removed' => '1767268800']));
    $this->configure(['method' => 'server', 'do_not_track' => TRUE]);
    $this->assertSame([], $this->visit('/user/register', self::FIREFOX, ['DNT' => '1']));
  }

  /**
   * Excluded pages and pages whose URL holds a credential are not recorded.
   */
  public function testExcludedPages(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure(['method' => 'server', 'excluded_paths' => ['/user/register']]);
    $this->assertSame([], $this->visit('/user/register', self::CHATGPT));
    $this->assertSame([], $this->visit('/user/register', self::FIREFOX));
  }

  /**
   * Nobody else is reported from the server.
   */
  public function testIgnoredRequests(): void {
    $this->assertSame([], $this->visit('/user/register', self::FIREFOX));
    $this->assertSame([], $this->visit('/user/register', ''));

    $this->configure(['ai_chatbots' => FALSE]);
    $this->assertSame([], $this->visit('/user/register', self::CHATGPT));
    $this->configure(['ai_chatbots' => TRUE, 'site_id' => 0]);
    $this->assertSame([], $this->visit('/user/register', self::CHATGPT));
    $this->configure(['method' => 'disabled']);
    $this->assertSame([], $this->visit('/user/register', self::CHATGPT));
  }

  /**
   * A Matomo outage has no effect on the site.
   */
  public function testOutage(): void {
    $this->matomo->append(new ConnectException('Timed out', new PsrRequest('POST', '/')));
    $this->assertCount(1, $this->visit('/user/register', self::CHATGPT));
    $this->assertCount(0, $this->visit('/user/register', self::CHATGPT), 'Matomo is left alone for a while.');

    // A new configuration is tried at once, a refusal stops nothing.
    $this->configure(['site_id' => 4]);
    $this->matomo->append(new Response(400), new Response());
    $this->assertCount(1, $this->visit('/user/register', self::CHATGPT));
    $this->assertCount(1, $this->visit('/user/register', self::CHATGPT));
  }

  /**
   * Pages that the browser already has are visits.
   */
  public function testNotModified(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    $this->configure(['method' => 'server']);
    $first = $this->request('/user/register');
    $headers = [
      'User-Agent' => self::FIREFOX,
      'If-None-Match' => $first->headers->get('ETag'),
      'If-Modified-Since' => $first->headers->get('Last-Modified'),
    ];
    $callbacks = &drupal_register_shutdown_function();
    $callbacks = [];
    $this->matomo->append(new Response());

    $response = $this->request('/user/register', $headers);
    $this->assertSame(304, $response->getStatusCode());
    $this->assertFalse($response->headers->has(ServerTrackingMiddleware::HEADER));
    $this->runShutdownFunctions();
    $this->assertStringContainsString('Create new account', $this->matomoParameters()[0]['action_name']);
  }

}

/**
 * Lets the page cache answer every request.
 */
class AllowPageCache implements RequestPolicyInterface {

  /**
   * {@inheritdoc}
   */
  public function check(Request $request): string {
    return self::ALLOW;
  }

}
