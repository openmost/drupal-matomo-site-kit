<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\matomo_site_kit\Form\SettingsForm;
use Drupal\matomo_site_kit\Hook\AnnotationHooks;
use Drupal\matomo_site_kit\Hook\RequirementsHooks;
use Drupal\matomo_site_kit\LegacyModuleImporter;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\ReportBuilder;
use Drupal\matomo_site_kit\Controller\ReportController;
use Drupal\node\Entity\Node;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the settings form, the reports and the status report.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit\Form\SettingsForm
 * @group matomo_site_kit
 */
#[CoversClass(SettingsForm::class)]
#[CoversClass(MatomoConnection::class)]
#[CoversClass(AnnotationHooks::class)]
#[CoversClass(ReportBuilder::class)]
#[CoversClass(ReportController::class)]
#[CoversClass(LegacyModuleImporter::class)]
#[CoversClass(RequirementsHooks::class)]
#[Group('matomo_site_kit')]
#[RunTestsInSeparateProcesses]
class AdministrationTest extends MatomoSiteKitKernelTestBase {

  /**
   * Submits the settings form.
   */
  protected function submit(array $values): FormStateInterface {
    $form_state = (new FormState())->setValues($values + [
      'host' => 'https://matomo.example.com',
      'site_id' => '',
      'method' => 'tag_manager',
      'container_id' => 'abcd1234',
      'datalayer' => ['name' => '_mtm', 'page_context' => TRUE, 'config' => TRUE, 'forms' => TRUE],
      'site_search' => TRUE,
      'account_events' => TRUE,
      'site_search_target' => 'tracker',
      'ai_chatbots' => TRUE,
      'heartbeat_enabled' => NULL,
      'heartbeat' => '15',
      'contact_links' => TRUE,
      'form_events' => TRUE,
      'consent_service' => '',
      'error_pages' => TRUE,
      'message_types' => [],
      'do_not_track' => FALSE,
      'domains' => '',
      'custom_code' => '',
      'custom_dimensions' => [['id' => '', 'key' => '']],
      'consent_mode' => 'none',
      'user_id' => FALSE,
      'user_data' => FALSE,
      'excluded_roles' => [],
      'excluded_paths' => '',
      'reports_site_id' => '',
      'token' => '',
      'server_token' => '',
      'annotations' => ['content_types' => [], 'format' => '{title}'],
    ]);
    $form_state->setProgrammedBypassAccessCheck(FALSE);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $form_state);
    return $form_state;
  }

  /**
   * Pasted values are cleaned and saved with the right types.
   */
  public function testSave(): void {
    $site = new Response(200, [], '{"idsite":12,"name":"City of Example"}');
    $this->matomo->append(new Response(200, [], 'x={"idsite":99};window.MatomoTagManager.addContainer({"id":"wxyz9876","isTagFireLimitAllowedInPreviewMode":0,"idsite":12,"versionName":"v1"},Templates);'), $site);
    $form_state = $this->submit([
      'host' => 'matomo.example.com/index.php?module=CoreHome',
      'container_id' => '<script>g.src="https://matomo.example.com/js/container_wxyz9876.js";</script>',
      'excluded_roles' => ['authenticated' => 'authenticated'],
      'excluded_paths' => "/private\n\n/intranet/*",
      'token' => 'secret',
    ]);

    $this->assertSame([], $form_state->getErrors());
    $config = $this->config('matomo_site_kit.settings');
    $this->assertSame('https://matomo.example.com', $config->get('host'));
    // The site ID is the one of the container.
    $this->assertSame(12, $config->get('site_id'));
    $this->assertSame('wxyz9876', $config->get('container_id'));
    $this->assertSame(['authenticated'], $config->get('excluded_roles'));
    $this->assertSame(['/private', '/intranet/*'], $config->get('excluded_paths'));
    $this->assertSame('https://matomo.example.com/js/container_wxyz9876.js', (string) $this->matomoRequests[0]['request']->getUri());

    // The token must not be exported with the configuration.
    $this->assertStringNotContainsString('secret', serialize($config->getRawData()));
    $this->assertTrue($this->container->get(MatomoConnection::class)->hasToken());
    $messages = implode(' ', $this->container->get('messenger')->messagesByType('status'));
    $this->assertStringContainsString('City of Example', $messages);
  }

  /**
   * Tracking can be switched off without losing the other settings.
   */
  public function testDisabled(): void {
    $this->assertSame([], $this->submit(['method' => 'disabled', 'reports_site_id' => '5'])->getErrors());
    $config = $this->config('matomo_site_kit.settings');
    $this->assertSame('disabled', $config->get('method'));
    $this->assertSame('abcd1234', $config->get('container_id'));
    $this->assertSame(5, $config->get('site_id'));
  }

  /**
   * Options of the classic code. Custom code needs its own permission.
   */
  public function testCustomCode(): void {
    $this->matomo->append(...array_fill(0, 3, new Response(200, [], 'x')));
    $classic = ['method' => 'classic', 'site_id' => '3', 'domains' => "www.example.com\n*.example.org"];
    $code = "_paq.push(['setDownloadClasses', 'doc']);";

    $this->setCurrentUser($this->createUser(['administer matomo site kit']));
    $this->submit($classic + ['custom_code' => $code]);
    $this->assertSame('', $this->config('matomo_site_kit.settings')->get('custom_code'));
    $this->assertSame(['www.example.com', '*.example.org'], $this->config('matomo_site_kit.settings')->get('domains'));

    $this->setCurrentUser($this->createUser(['administer matomo site kit', 'add matomo site kit code']));
    $this->submit($classic + ['custom_code' => $code . "\r\n"]);
    $this->assertSame($code, $this->config('matomo_site_kit.settings')->get('custom_code'));

    $this->assertSame(0, $this->config('matomo_site_kit.settings')->get('heartbeat'));
    $this->submit($classic + ['heartbeat_enabled' => TRUE, 'heartbeat' => '30']);
    $this->assertSame(30, $this->config('matomo_site_kit.settings')->get('heartbeat'));

    $this->assertArrayHasKey('custom_code', $this->submit($classic + ['custom_code' => '</script><b>'])->getErrors());
    $this->assertArrayHasKey('domains', $this->submit(['domains' => 'https://example.com'] + $classic)->getErrors());
  }

  /**
   * The test uses what is typed, but never sends the saved token elsewhere.
   */
  public function testConnectionTest(): void {
    $this->container->get(MatomoConnection::class)->setToken('saved');
    $test = function (array $input): string {
      $form = [];
      $form_state = (new FormState())->setUserInput($input + ['method' => 'classic', 'site_id' => '3']);
      return Json::encode(SettingsForm::create($this->container)->testConnection($form, $form_state)->getCommands());
    };

    $this->assertStringContainsString('Enter the URL', $test(['host' => 'javascript:alert(1)']));
    $this->assertCount(0, $this->matomoRequests);

    $this->matomo->append(new Response(200, [], 'x'), new Response(200, [], '{"name":"<b>City</b>"}'));
    $answer = $test(['host' => 'https://matomo.example.com/index.php']);
    $this->assertStringContainsString('"args":["https:\/\/matomo.example.com"]', $answer);
    $this->assertStringNotContainsString('<b>', Json::decode($answer)[2]['message']);
    $this->assertStringContainsString('City', $answer);
    $this->assertSame('saved', $this->matomoParameters()[1]['token_auth']);

    $this->matomo->append(new Response(404));
    $answer = $test(['host' => 'https://other.example.com/']);
    $this->assertStringContainsString('could not load', $answer);
    $this->assertStringContainsString('was not tested', $answer);
    $this->assertCount(3, $this->matomoRequests);

    $this->matomo->append(new Response(200, [], 'x'), new Response(200, [], '{"result":"error","message":"No"}'));
    $this->assertStringContainsString('refused', $test(['host' => 'other.example.com', 'token' => 'typed']));
    $this->assertSame('typed', $this->matomoParameters()[4]['token_auth']);
  }

  /**
   * The script check never follows a redirect, like the API calls.
   */
  public function testFetchScriptRedirect(): void {
    $connection = $this->container->get(MatomoConnection::class);

    $this->matomo->append(new Response(302, ['Location' => 'https://elsewhere.example.com/matomo.js']));
    $this->assertNull($connection->fetchScript('https://matomo.example.com/matomo.js'));
    $this->assertCount(1, $this->matomoRequests);

    $this->matomo->append(new Response(200, [], 'script'));
    $this->assertSame('script', $connection->fetchScript('https://matomo.example.com/matomo.js'));
  }

  /**
   * The token can be deleted alone.
   */
  public function testDeleteToken(): void {
    $connection = $this->container->get(MatomoConnection::class);
    $connection->setToken('secret');
    SettingsForm::create($this->container)->deleteToken();
    $this->assertFalse($connection->hasToken());
  }

  /**
   * The token of an instance is never sent to another one.
   */
  public function testOtherInstance(): void {
    $connection = $this->container->get(MatomoConnection::class);
    $connection->setToken('secret');
    $server = ['method' => 'server', 'container_id' => '', 'site_id' => '5', 'host' => 'https://other.example.com'];
    $this->assertArrayHasKey('server_token', $this->submit($server)->getErrors());
    $this->assertTrue($connection->hasToken());

    $this->matomo->append(new Response(), new Response());
    $this->assertSame([], $this->submit(['host' => 'https://matomo.example.com/'])->getErrors());
    $this->assertTrue($connection->hasToken());
    $this->assertSame([], $this->submit(['host' => 'https://other.example.com'])->getErrors());
    $this->assertFalse($connection->hasToken());
    $this->assertStringContainsString('was deleted', implode(' ', $this->container->get('messenger')->messagesByType('warning')));
  }

  /**
   * The block with the key figures is rendered once Matomo has answered.
   */
  public function testSummaryBlock(): void {
    $client = $this->container->get('http_client');
    $this->enableModules(['block']);
    $this->container->set('http_client', $client);
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->matomo->append(new Response(503));
    $build = $this->container->get('plugin.manager.block')->createInstance('matomo_site_kit_summary')->build();
    $this->assertStringContainsString('Matomo', (string) $this->container->get('renderer')->renderRoot($build));
    $this->assertCount(1, $this->matomoRequests);
  }

  /**
   * Custom dimensions are saved row by row, empty rows are ignored.
   */
  public function testCustomDimensions(): void {
    $this->configure(['custom_dimensions' => [2 => 'page_type', 5 => 'content_type']]);
    $saved = fn (): array => $this->config('matomo_site_kit.settings')->get('custom_dimensions');
    $submit = fn (array $row, array $other = ['id' => '', 'key' => '']): array => $this->submit([
      'method' => 'classic',
      'site_id' => '5',
      'custom_dimensions' => [$row, $other],
    ])->getErrors();

    $row = ['id' => '7', 'key' => 'locale'];
    $this->assertArrayHasKey('custom_dimensions][0][id', $submit(['id' => '', 'key' => 'locale']));
    $this->assertArrayHasKey('custom_dimensions][0][key', $submit(['id' => '7', 'key' => '']));
    $this->assertArrayHasKey('custom_dimensions][1][id', $submit($row, $row));
    $this->assertSame([2 => 'page_type', 5 => 'content_type'], $saved());

    $this->matomo->append(new Response(), new Response());
    $this->assertSame([], $submit($row));
    $this->assertSame([7 => 'locale'], $saved());

    // Tag Manager does not show them and must not delete them.
    $this->assertSame([], $this->submit([])->getErrors());
    $this->assertSame([7 => 'locale'], $saved());
  }

  /**
   * With Tag Manager, the site of the reports can be set by hand.
   */
  public function testReportsSite(): void {
    $this->matomo->append(new Response(200, [], 'MatomoTagManager.addContainer({"id":"abcd1234","idsite":12},Templates);'));
    $this->assertSame([], $this->submit(['reports_site_id' => '5'])->getErrors());
    $this->assertSame(5, $this->config('matomo_site_kit.settings')->get('site_id'));
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('warning'));
  }

  /**
   * The server-side method needs the site ID and the token.
   */
  public function testServer(): void {
    $server = ['method' => 'server', 'container_id' => '', 'site_id' => '5'];
    $this->assertArrayHasKey('server_token', $this->submit($server)->getErrors());

    $this->matomo->append(new Response(), new Response(200, [], '{"name":"City of Example"}'), new Response());
    $this->assertSame([], $this->submit($server + ['server_token' => 'secret'])->getErrors());
    $this->assertSame('secret', $this->container->get(MatomoConnection::class)->token());
    // The saved token is enough next time.
    $this->assertSame([], $this->submit($server)->getErrors());
  }

  /**
   * The classic code asks for the site ID, and for no container.
   */
  public function testClassic(): void {
    $classic = ['method' => 'classic', 'container_id' => ''];
    $this->assertArrayHasKey('site_id', $this->submit($classic)->getErrors());

    $this->matomo->append(new Response());
    $this->assertSame([], $this->submit($classic + ['site_id' => '5'])->getErrors());
    $this->assertSame(5, $this->config('matomo_site_kit.settings')->get('site_id'));
  }

  /**
   * Wrong values are refused on their own field.
   */
  public function testValidation(): void {
    $this->assertArrayHasKey('host', $this->submit(['host' => 'https://"><script>'])->getErrors());
    $this->assertArrayHasKey('container_id', $this->submit(['container_id' => ''])->getErrors());
    $this->assertArrayHasKey('container_id', $this->submit(['container_id' => 'a b'])->getErrors());
    $this->assertArrayHasKey('excluded_paths', $this->submit(['excluded_paths' => 'private'])->getErrors());
  }

  /**
   * An unreachable container is a warning, the settings are saved.
   *
   * The site ID of the previous container must not be kept for another one.
   */
  public function testUnreachableContainer(): void {
    $this->matomo->append(new Response(404));
    $this->assertSame([], $this->submit(['container_id' => 'unpublished'])->getErrors());
    $this->assertSame('unpublished', $this->config('matomo_site_kit.settings')->get('container_id'));
    $this->assertSame(0, $this->config('matomo_site_kit.settings')->get('site_id'));
    $this->assertCount(1, $this->container->get('messenger')->messagesByType('warning'));
  }

  /**
   * Reports read Matomo once, with the token in the body of the request.
   */
  public function testReports(): void {
    $this->createContentType(['type' => 'news']);
    $node = Node::create(['type' => 'news', 'title' => 'Tram']);
    $node->save();
    $url = $node->toUrl('canonical', ['absolute' => TRUE])->toString();
    $controller = ReportController::create($this->container);
    $request = Request::create('/node/1/matomo', 'GET', ['days' => '7']);
    $this->assertSame([$url, 7], $controller->node($node, $request)['report']['#lazy_builder'][1]);
    $builder = $this->container->get(ReportBuilder::class);

    $this->assertStringContainsString('auth token', (string) $builder->site(7)['#markup']);
    $this->assertSame('', (string) $this->matomo->getLastRequest()?->getUri());

    $this->container->get(MatomoConnection::class)->setToken('secret');
    $row = [
      'label' => '/node/1',
      'nb_hits' => 1234,
      'nb_visits' => 900,
      'exit_rate' => '12%',
      'avg_time_on_page' => 61,
    ];
    $this->matomo->append(new Response(200, [], Json::encode([
      [$row],
      ['2026-01-01' => [$row], '2026-01-02' => []],
    ])));
    $items = $builder->url($url, 7)['kpis']['#items'];
    $this->assertSame(["1\u{202F}234", '900', '12%', '1 min 1 sec'], array_column($items, 'value'));
    $this->assertSame('M0 5L100 95', $items[0]['line']);

    $this->assertSame('', $this->matomo->getLastRequest()->getUri()->getQuery());
    $parameters = $this->matomoParameters()[0];
    $this->assertSame('secret', $parameters['token_auth']);
    parse_str($parameters['urls'][0], $report);
    $this->assertSame($url, $report['pageUrl']);
    [$start, $end] = array_map('strtotime', explode(',', $report['date']));
    $this->assertSame(6, (int) round(($end - $start) / 86400));

    // The second time, the empty queue of answers would raise an exception.
    $builder->url($url, 7);
    $this->assertCount(1, $this->matomoRequests);
  }

  /**
   * One refused report does not hide the others.
   */
  public function testOverview(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->matomo->append(new Response(200, [], Json::encode([
      ['nb_visits' => 30, 'nb_pageviews' => 64, 'avg_time_on_site' => 90],
      [
        '2026-01-01' => ['nb_visits' => 10, 'nb_pageviews' => 24],
        '2026-01-02' => ['nb_visits' => 20, 'nb_pageviews' => 40],
      ],
      [
        ['label' => 'Direct Entry', 'nb_visits' => 24, 'referrer_type' => 1],
        ['label' => 'Websites', 'nb_visits' => 6, 'referrer_type' => 3],
      ],
      [['label' => '<b>/home</b>', 'nb_hits' => 40, 'nb_visits' => 25]],
      ['result' => 'error', 'message' => 'The plugin Events is not enabled.'],
      ['2026-01-01' => ['avg_time_server' => 0.4, 'avg_time_network' => 0.1], '2026-01-02' => []],
    ])));
    $build = ReportController::create($this->container)->overview(Request::create('/admin/reports/matomo'));
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('1 min 30 sec', $html);
    $this->assertStringContainsString('<td data-y="50">20</td>', $html);
    $this->assertStringContainsString('Direct Entry: 24 (80%)', $html);
    $this->assertStringContainsString('0.40 s', $html);
    $this->assertStringContainsString('No data for this period.', $html);
    $this->assertStringNotContainsString('<b>/home</b>', $html);
  }

  /**
   * An error of Matomo is shown as such, and the next page does not wait.
   */
  public function testReportError(): void {
    $connection = $this->container->get(MatomoConnection::class);
    $builder = $this->container->get(ReportBuilder::class);
    $this->matomo->append(
      new Response(200, [], '{"result":"error","message":"Unable to authenticate"}'),
      new Response(500),
      new Response(302, ['Location' => 'https://other.example.com/']),
      new Response(200, [], '<html>Maintenance</html>'),
      new Response(200, [], '["odd",{"2026-01-01":"odd","2026-01-02":null},{"odd":1}]'),
    );

    for ($request = 1; $request <= 4; $request++) {
      $connection->setToken('token' . $request);
      $this->assertStringContainsString('did not answer', (string) $builder->site(7)['#markup']);
      $this->assertStringContainsString('did not answer', (string) $builder->site(7)['#markup']);
      $this->assertCount($request, $this->matomoRequests);
    }
    $connection->setToken('token5');
    $this->assertStringContainsString('did not answer', (string) $builder->site(7)['#markup']);
  }

  /**
   * Content is annotated once, when it becomes public.
   */
  public function testAnnotations(): void {
    $this->createContentType(['type' => 'news', 'name' => 'News item']);
    $this->createContentType(['type' => 'page']);
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure([
      'annotations' => ['content_types' => ['news'], 'format' => '{content_type}: {title} {url}'],
    ]);
    $this->matomo->append(new Response(200, [], '{}'), new Response(200, [], '{}'));

    Node::create(['type' => 'page', 'title' => 'Not annotated'])->save();
    $draft = Node::create(['type' => 'news', 'title' => 'Tram', 'status' => 0]);
    $draft->save();
    $this->runShutdownFunctions();
    $this->assertCount(0, $this->matomoRequests);

    $draft->setPublished()->save();
    $this->runShutdownFunctions();
    $draft->setTitle('Tram line')->save();
    $this->runShutdownFunctions();
    $this->assertCount(1, $this->matomoRequests);

    Node::create(['type' => 'news', 'title' => 'Library'])->save();
    $this->runShutdownFunctions();
    $annotations = $this->matomoParameters();
    $this->assertCount(2, $annotations);
    $this->assertSame('Annotations.add', $annotations[0]['method']);
    $this->assertSame('News item: Tram ' . $draft->toUrl('canonical', ['absolute' => TRUE])->toString(), $annotations[0]['note']);
    $this->assertSame('3', $annotations[0]['idSite']);
  }

  /**
   * Each page needs its permission.
   */
  public function testAccess(): void {
    $this->createContentType(['type' => 'news']);
    $node = Node::create(['type' => 'news', 'title' => 'Tram']);
    $node->save();
    $unpublished = Node::create(['type' => 'news', 'title' => 'Draft', 'status' => 0]);
    $unpublished->save();

    $editor = $this->createUser(['access content', 'view matomo site kit reports']);
    $this->assertTrue(Url::fromRoute('matomo_site_kit.report')->access($editor));
    $this->assertTrue(Url::fromRoute('matomo_site_kit.node_report', ['node' => $node->id()])->access($editor));
    $this->assertFalse(Url::fromRoute('matomo_site_kit.node_report', ['node' => $unpublished->id()])->access($editor));
    $this->assertFalse(Url::fromRoute('matomo_site_kit.settings')->access($editor));

    $visitor = $this->createUser(['access content']);
    $this->assertFalse(Url::fromRoute('matomo_site_kit.report')->access($visitor));
    $this->assertFalse(Url::fromRoute('matomo_site_kit.node_report', ['node' => $node->id()])->access($visitor));
  }

  /**
   * The settings of the Matomo Analytics module are taken over.
   */
  public function testLegacyImport(): void {
    $importer = $this->container->get(LegacyModuleImporter::class);
    $this->assertFalse($importer->import());

    // The other module is not installed, its schema is unknown here.
    $this->container->get('config.storage')->write('matomo.settings', [
      'site_id' => '7',
      'url_http' => 'http://stats.example.com/',
      'url_https' => 'https://stats.example.com/',
      'track' => ['userid' => TRUE, 'mailto' => FALSE, 'messages' => ['error' => 'error', 'status' => 0]],
      'privacy' => ['disablecookies' => TRUE, 'donottrack' => TRUE],
      'visibility' => [
        'user_role_mode' => 1,
        'user_role_roles' => ['authenticated' => 'authenticated'],
        'request_path_mode' => 0,
        'request_path_pages' => "/admin\n/admin/*\r\n/batch\n/node/*/*\n/private",
      ],
    ]);
    $this->container->get('config.storage')->write('matomo_tagmanager.container.main', [
      'status' => TRUE,
      'container_url' => 'https://stats.example.com/js/container_legacy12.js',
    ]);
    $this->container->get('config.factory')->reset();

    $this->assertTrue($importer->import());
    $config = $this->config('matomo_site_kit.settings');
    $this->assertSame('disabled', $config->get('method'));
    $this->assertSame('https://stats.example.com', $config->get('host'));
    $this->assertSame(7, $config->get('site_id'));
    $this->assertSame('legacy12', $config->get('container_id'));
    $this->assertSame('disable_cookies', $config->get('consent_mode'));
    $this->assertTrue($config->get('user_id'));
    $this->assertSame(['authenticated'], $config->get('excluded_roles'));
    $this->assertSame(['/node/*/*', '/private'], $config->get('excluded_paths'));
    $this->assertSame(['error'], $config->get('message_types'));
    $this->assertTrue($config->get('do_not_track'));
    $this->assertFalse($config->get('contact_links'));
  }

  /**
   * The status report tells whether tracking works.
   */
  public function testStatusReport(): void {
    $hooks = $this->container->get(RequirementsHooks::class);
    $severity = static function () use ($hooks): int {
      $severity = $hooks->runtimeRequirements()['matomo_site_kit']['severity'];
      return is_int($severity) ? $severity : $severity->value;
    };

    $this->assertSame(0, $severity());
    $this->configure(['method' => 'disabled']);
    $this->assertSame(1, $severity());
    $this->configure(['method' => 'tag_manager', 'host' => '']);
    $this->assertSame(1, $severity());
    $this->configure(['method' => 'server']);
    $this->assertSame(2, $severity());
  }

  /**
   * The opt-out block loads the form of the instance.
   */
  public function testOptOutBlock(): void {
    $this->enableModules(['block']);
    $block = $this->container->get('plugin.manager.block')->createInstance('matomo_site_kit_opt_out', ['show_intro' => FALSE]);
    $build = $block->build();
    $src = $build['script']['#attributes']['src'];
    $this->assertStringStartsWith('https://matomo.example.com/index.php?module=CoreAdminHome&action=optOutJS', $src);
    $this->assertStringContainsString('divId=' . $build['container']['#attributes']['id'], $src);
    $this->assertStringContainsString('showIntro=0', $src);
    $this->assertStringNotContainsString('useCookiesTimeout', $src);
    $this->assertTrue($build['#attached']['drupalSettings']['matomoSiteKit']['optOut']);

    $this->configure(['method' => 'server']);
    $this->assertStringContainsString('useCookiesTimeout=0', $block->build()['script']['#attributes']['src']);
  }

}
