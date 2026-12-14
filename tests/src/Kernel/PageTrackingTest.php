<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\NestedArray;
use Drupal\contact\Entity\ContactForm;
use Drupal\contact\Entity\Message;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\csp\Csp;
use Drupal\csp\Event\PolicyAlterEvent;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Site\Settings;
use Drupal\matomo_site_kit\ConsentServices;
use Drupal\matomo_site_kit\Hook\PageHooks;
use Drupal\matomo_site_kit\Hook\VisitorEventHooks;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\matomo_site_kit\VisitorEvents;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\field\Traits\EntityReferenceFieldCreationTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests what the module adds to pages.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit\Hook\PageHooks
 * @group matomo_site_kit
 */
#[CoversClass(PageHooks::class)]
#[Group('matomo_site_kit')]
#[RunTestsInSeparateProcesses]
class PageTrackingTest extends MatomoSiteKitKernelTestBase {

  use EntityReferenceFieldCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createContentType(['type' => 'news', 'name' => 'News item']);
  }

  /**
   * Creates a vocabulary, its terms and an article that uses them.
   */
  protected function createTaggedNode(array $terms): Node {
    Vocabulary::create(['vid' => 'topic', 'name' => 'Topic'])->save();
    $this->createEntityReferenceField('node', 'news', 'field_topic', 'Topic', 'taxonomy_term', 'default', [], FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED);

    $ids = [];
    foreach ($terms as $name => $published) {
      $term = Term::create(['vid' => 'topic', 'name' => $name, 'status' => $published]);
      $term->save();
      $ids[] = $term->id();
    }
    $node = Node::create([
      'type' => 'news',
      'title' => 'A new tram line',
      'created' => 1767268800,
      'field_topic' => $ids,
    ]);
    $node->save();
    return $node;
  }

  /**
   * The dataLayer is filled before the container starts.
   */
  public function testTagManager(): void {
    $node = $this->createTaggedNode(['Transport' => TRUE, 'Urban planning' => TRUE, 'Draft' => FALSE]);
    $snippet = $this->snippet('/node/' . $node->id());

    $this->assertStringContainsString('"matomo":{"host":"https:\/\/matomo.example.com","site_id":3,"container_id":"abcd1234"},"drupal":{"environment":"production"}', $snippet);
    $this->assertStringContainsString('https:\/\/matomo.example.com\/js\/container_abcd1234.js', $snippet);
    $this->assertLessThan(strpos($snippet, 'mtm.Start'), strpos($snippet, '"page_type"'));

    $context = $this->pageContext('/node/' . $node->id());
    $this->assertSame('news', $context['page_type']);
    $this->assertSame('News item', $context['content_type']);
    $this->assertSame((int) $node->id(), $context['content_id']);
    $this->assertSame('2026-01-01', $context['content_published']);
    $this->assertSame('en', $context['locale']);
    $this->assertSame('logged_out', $context['user_login_status']);
    // Unpublished terms stay private.
    $this->assertSame('Transport, Urban planning', $context['topic']);

    // The container sets the dimensions, whatever was saved for other methods.
    $this->configure(['custom_dimensions' => [1 => 'page_type']]);
    $this->assertStringNotContainsString('_paq', $this->snippet('/node/' . $node->id()));
  }

  /**
   * The type of a content keeps its name on the translated pages.
   */
  public function testContentTypeLanguage(): void {
    $this->enableModules(['language']);
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $language_manager = $this->container->get('language_manager');
    $this->assertInstanceOf(ConfigurableLanguageManagerInterface::class, $language_manager);
    $language_manager->getLanguageConfigOverride('fr', 'node.type.news')->set('name', 'Article')->save();
    $node = $this->createTaggedNode([]);

    $language_manager->setConfigOverrideLanguage($language_manager->getLanguage('fr'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node_type');
    $storage->resetCache();
    $this->assertSame('Article', $storage->load('news')->label());
    $this->assertSame('News item', $this->pageContext('/node/' . $node->id())['content_type']);
  }

  /**
   * The environment comes from settings.php, else from the hosting platform.
   */
  public function testEnvironment(): void {
    $settings = $this->container->get(TrackingSettings::class);
    $this->assertSame('production', $settings->environment());

    putenv('PANTHEON_ENVIRONMENT=test');
    $this->assertSame('staging', $settings->environment());
    putenv('PANTHEON_ENVIRONMENT=feature-x');
    $this->assertSame('feature-x', $settings->environment());

    $this->setSetting('matomo_site_kit.environment', 'qa');
    $this->assertSame('qa', $settings->environment());
    putenv('PANTHEON_ENVIRONMENT');
  }

  /**
   * Browsers connect early to the domains that serve and receive the tracking.
   */
  public function testResourceHints(): void {
    $hints = function (): array {
      preg_match_all('#<link rel="(preconnect|dns-prefetch|preload)" href="([^"]+)"#', (string) $this->request('/user/register')->getContent(), $matches);
      return array_combine($matches[1], $matches[2]);
    };
    $this->assertSame([
      'preconnect' => 'https://matomo.example.com',
      'preload' => 'https://matomo.example.com/js/container_abcd1234.js',
    ], $hints());

    $this->configure(['host' => 'https://acme.matomo.cloud']);
    $this->assertSame([
      'preconnect' => 'https://cdn.matomo.cloud',
      'dns-prefetch' => 'https://acme.matomo.cloud',
      'preload' => 'https://cdn.matomo.cloud/acme.matomo.cloud/container_abcd1234.js',
    ], $hints());

    $this->configure(['method' => 'server']);
    $this->assertSame([], $hints());
  }

  /**
   * Form submissions go to the dataLayer, which only containers read.
   */
  public function testForms(): void {
    $this->assertSame('_mtm', $this->drupalSettings('/user/register')['forms']);

    $this->configure(['datalayer' => ['name' => 'dataLayer', 'config' => TRUE, 'page_context' => TRUE, 'forms' => TRUE]]);
    $this->assertSame('dataLayer', $this->drupalSettings('/user/register')['forms']);

    $this->configure(['method' => 'classic']);
    $this->assertArrayNotHasKey('forms', $this->drupalSettings('/user/register'));
  }

  /**
   * Each kind of page has its type.
   */
  public function testPageTypes(): void {
    $this->createTaggedNode(['Transport' => TRUE]);

    $context = $this->pageContext('/user/register');
    $this->assertSame('user_register', $context['page_type']);
    $this->assertSame('Create new account', $context['content_title']);
    $this->assertSame('/user/register', $context['content_path']);
    $this->assertSame('/missing', $this->pageContext('/missing')['content_path']);

    // The name of a user is nowhere in the context.
    $user = $this->createUser(['access user profiles'], 'jane');
    $this->setCurrentUser($user);
    $context = $this->pageContext('/user/' . $user->id());
    $this->assertSame('user_profile', $context['page_type']);
    $this->assertSame((int) $user->id(), $context['content_id']);
    $this->assertStringNotContainsString('jane', serialize($context));
    $this->setCurrentUser(new AnonymousUserSession());

    PathAlias::create(['path' => '/node/1', 'alias' => '/about/privacy-policy'])->save();
    $this->assertSame('legal', $this->pageContext('/node/1')['page_type']);
    $this->assertSame('error_404', $this->pageContext('/missing')['page_type']);

    $context = $this->pageContext('/taxonomy/term/1');
    $this->assertSame('taxonomy_topic', $context['page_type']);
    $this->assertSame('topic', $context['vocabulary']);
    $this->assertSame('Transport', $context['content_title']);
    $this->assertSame('Transport', $context['topic']);
  }

  /**
   * The front page wins over the type of the page it shows.
   */
  public function testFrontPage(): void {
    $this->assertSame('home', $this->pageContext('/')['page_type']);
  }

  /**
   * The shared dataLayer replaces the one of Matomo, it is not a copy.
   */
  public function testSharedDataLayer(): void {
    $this->config('matomo_site_kit.settings')->set('datalayer.name', 'dataLayer')->save();
    $this->configure(['site_id' => 0]);
    $snippet = $this->snippet('/user/register');

    $this->assertStringContainsString('window.dataLayer.push({"page_type":"user_register"', $snippet);
    // The site ID is optional with Tag Manager.
    $this->assertStringContainsString('"matomo":{"host":"https:\/\/matomo.example.com","container_id":"abcd1234"},"drupal":{"environment":"production"}', $snippet);
    $this->assertSame(1, substr_count($snippet, '_mtm.push('));
    $this->assertStringContainsString('container_abcd1234.js', $snippet);
  }

  /**
   * Content cannot inject markup or code through the dataLayer.
   */
  public function testEscaping(): void {
    $name = '</script><script>alert("1")</script>\'';
    $node = $this->createTaggedNode([$name => TRUE]);

    $this->assertStringNotContainsString('alert("1")', (string) $this->snippet('/node/' . $node->id()));
    $this->assertSame($name, $this->pageContext('/node/' . $node->id())['topic']);
  }

  /**
   * The classic code carries the consent mode and the custom dimensions.
   */
  public function testClassic(): void {
    $this->configure([
      'method' => 'classic',
      'consent_mode' => 'require_cookie_consent',
      'heartbeat' => 15,
      'custom_dimensions' => [4 => 'page_type', 5 => 'topic'],
    ]);
    $snippet = $this->snippet('/user/register');

    $this->assertStringContainsString('_paq.push(["requireCookieConsent"]);', $snippet);
    $this->assertStringContainsString('_paq.push(["setTrackerUrl","https:\/\/matomo.example.com\/matomo.php"]);', $snippet);
    $this->assertStringContainsString('_paq.push(["setSiteId","3"]);', $snippet);
    $this->assertStringContainsString('_paq.push(["enableHeartBeatTimer",15]);', $snippet);
    $this->assertStringContainsString('_paq.push(["setCustomDimension",4,"user_register"]);', $snippet);
    $this->assertStringNotContainsString('"setCustomDimension",5', $snippet);
    $this->assertStringContainsString('_paq.push(["trackPageView"]);', $snippet);
    $this->assertStringNotContainsString('_mtm', $snippet);
  }

  /**
   * Hybrid tracking measures everyone and waits for consent for the full data.
   */
  public function testHybrid(): void {
    $this->configure(['method' => 'classic', 'consent_mode' => 'hybrid']);
    $snippet = $this->snippet('/user/register');

    // Matomo before 6.1 throws on a method it does not know.
    $this->assertStringContainsString('_paq.push([function(){if(this.requireConsentForRestrictedData){this.requireConsentForRestrictedData();}}]);_paq.push(["setTrackerUrl"', $snippet);
    $this->assertStringNotContainsString('requireConsent"', $snippet);
    $this->assertStringNotContainsString('requireCookieConsent', $snippet);
  }

  /**
   * Nothing is added while tracking is off or incomplete.
   *
   * @dataProvider inactiveProvider
   */
  #[DataProvider('inactiveProvider')]
  public function testInactive(array $settings): void {
    $this->configure($settings);
    $this->assertSame('', $this->snippet('/user/register'));
  }

  /**
   * Data provider for testInactive().
   */
  public static function inactiveProvider(): array {
    return [
      'switched off' => [['method' => 'disabled']],
      'no host' => [['host' => '']],
      'no site' => [['method' => 'classic', 'site_id' => 0]],
      'no container' => [['container_id' => '']],
      'excluded path' => [['excluded_paths' => ['/user/*']]],
      'excluded path in another case' => [['excluded_paths' => ['/User/Register']]],
    ];
  }

  /**
   * Pages whose URL holds a credential are never tracked.
   */
  public function testSecretUrls(): void {
    $this->assertNotSame('', $this->snippet('/user/password'));
    $this->assertSame('', $this->snippet('/user/password?name=jane@example.com'));
    $this->assertSame('', $this->snippet('/user/register?pass-reset-token=secret'));

    // These pages are refused, the error page has the same address.
    $account = $this->createUser(['access content']);
    $this->setCurrentUser($account);
    foreach (['/user/reset/' . $account->id() . '/1/secret/login', '/admin/config'] as $path) {
      $response = $this->request($path);
      $this->assertSame(403, $response->getStatusCode());
      $this->assertStringNotContainsString('_mtm', (string) $response->getContent());
    }
  }

  /**
   * Excluded roles keep the dataLayer but load no tracker.
   */
  public function testExcludedRoles(): void {
    $account = $this->createUser(['access content']);
    $this->setCurrentUser($account);
    $node = Node::create(['type' => 'news', 'title' => 'Tracked']);
    $node->save();
    $this->configure(['excluded_roles' => ['authenticated']]);

    $attachments = [];
    $this->container->get(PageHooks::class)->pageAttachments($attachments);
    $snippet = (string) $attachments['#attached']['html_head'][0][0]['#value'];
    $this->assertStringContainsString('"user_login_status":"logged_in"', $snippet);
    $this->assertStringNotContainsString('container_abcd1234.js', $snippet);
    $this->assertContains('user.roles', $attachments['#cache']['contexts']);

    $this->configure(['excluded_roles' => ['authenticated'], 'method' => 'classic']);
    $attachments = [];
    $this->container->get(PageHooks::class)->pageAttachments($attachments);
    $this->assertArrayNotHasKey('html_head', $attachments['#attached'] ?? []);
  }

  /**
   * Logins, logouts and registrations are handed over to the next page.
   */
  public function testAccountEvents(): void {
    $account = $this->createUser();
    $request = $this->container->get('request_stack')->getMainRequest();
    $cookie = function (string ...$hooks) use ($account, $request): array {
      $request->attributes->remove(VisitorEvents::ATTRIBUTE);
      foreach ($hooks as $hook) {
        $this->container->get('module_handler')->invoke('matomo_site_kit', $hook, [$account]);
      }
      return array_column($this->noteCookie(), 'event');
    };

    $this->assertSame(['login'], $cookie('user_login'));
    $this->assertSame(['logout'], $cookie('user_logout'));
    $this->assertSame(['sign_up'], $cookie('user_insert', 'user_login'));
    $this->assertSame([], $cookie());

    $settings = $this->drupalSettings('/user/login')['events'];
    $this->assertSame('_mtm', $settings['queue']);
    $this->assertSame(['category' => 'Auth', 'action' => 'Sign up'], $settings['definitions']['sign_up']);
    $this->configure(['method' => 'classic']);
    $this->assertSame('_paq', $this->drupalSettings('/user/login')['events']['queue']);

    // An account created by an administrator is not a registration.
    $this->setCurrentUser($account);
    $this->assertSame([], $cookie('user_insert'));

    $this->configure(['excluded_roles' => ['authenticated']]);
    $this->assertSame([], $cookie('user_login'));
    $this->configure(['excluded_roles' => [], 'method' => 'server']);
    $this->assertSame([], $cookie('user_login'));
    $this->configure(['method' => 'tag_manager', 'account_events' => FALSE]);
    $this->assertSame([], $cookie('user_login'));
  }

  /**
   * Events handed over to the next page by the current request.
   */
  protected function noteCookie(): array {
    $response = new Response();
    $request = $this->container->get('request_stack')->getMainRequest();
    $event = new ResponseEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    $this->container->get('matomo_site_kit.visitor_event_subscriber')->onRespond($event);
    return json_decode(($response->headers->getCookies()[0] ?? NULL)?->getValue() ?? '[]', TRUE);
  }

  /**
   * A contact form is tracked once Drupal has accepted it.
   */
  public function testContactForm(): void {
    if (!$this->container->get('extension.list.module')->exists('contact')) {
      $this->markTestSkipped('The Contact module is not available.');
    }
    $this->enableModules(['contact']);
    $this->installConfig(['contact']);
    ContactForm::create(['id' => 'feedback', 'label' => 'Website feedback'])->save();
    $this->assertSame([], $this->noteCookie());

    $form = [];
    $form_object = $this->container->get('entity_type.manager')->getFormObject('contact_message', 'default');
    $form_object->setEntity(Message::create(['contact_form' => 'feedback']));
    $form_state = (new FormState())->setFormObject($form_object);
    $this->container->get('module_handler')->invoke('matomo_site_kit', 'form_contact_message_form_alter', [&$form]);
    $handler = NestedArray::getValue($form, ['actions', 'submit', '#submit', 0]);
    $this->assertSame([VisitorEventHooks::class, 'submitContactMessage'], $handler);
    VisitorEventHooks::submitContactMessage($form, $form_state);
    $this->assertSame([['event' => 'contact_form_submit', 'form_id' => 'feedback', 'form_name' => 'Website feedback']], $this->noteCookie());
  }

  /**
   * A webform is tracked when it is completed, not when it is a draft.
   */
  public function testWebform(): void {
    if (!$this->container->get('extension.list.module')->exists('webform')) {
      $this->markTestSkipped('The Webform module is not available.');
    }
    $this->enableModules(['webform']);
    $this->installSchema('webform', ['webform']);
    $this->installEntitySchema('webform_submission');
    $this->installConfig(['webform']);
    Webform::create(['id' => 'survey', 'title' => 'Survey'])->save();

    $submission = WebformSubmission::create(['webform_id' => 'survey', 'in_draft' => TRUE]);
    $submission->save();
    $this->assertSame([], $this->noteCookie());
    $submission->set('in_draft', FALSE)->save();
    $expected = [['event' => 'webform_submit', 'form_id' => 'survey', 'form_name' => 'Survey']];
    $this->assertEquals($expected, $this->noteCookie());

    $this->container->get('request_stack')->getMainRequest()->attributes->remove(VisitorEvents::ATTRIBUTE);
    WebformSubmission::create(['webform_id' => 'survey'])->save();
    $this->assertEquals($expected, $this->noteCookie());
  }

  /**
   * The choice of the cookie banner is handed over to Matomo.
   */
  public function testConsentService(): void {
    $services = $this->createStub(ConsentServices::class);
    $services->method('resolve')->willReturn('klaro:matomo');
    $this->container->set(ConsentServices::class, $services);
    $consent = fn (): string => json_encode($this->drupalSettings('/user/login')['consent'] ?? NULL);

    $this->assertSame('{"provider":"klaro","service":"matomo","queue":"_mtm","granted":{"event":"cmp_consent_granted"},"denied":{"event":"cmp_consent_denied"}}', $consent());
    $this->configure(['method' => 'classic', 'consent_mode' => 'require_consent']);
    $this->assertStringContainsString('"granted":["rememberConsentGiven"]', $consent());
    $this->configure(['method' => 'classic', 'consent_mode' => 'require_cookie_consent']);
    $this->assertStringContainsString('"denied":["forgetCookieConsentGiven"]', $consent());
    $this->configure(['method' => 'classic', 'consent_mode' => 'hybrid']);
    $this->assertStringContainsString('"granted":["rememberConsentGiven"],"denied":["forgetConsentGiven"],"hybrid":true', $consent());
    $this->configure(['method' => 'classic', 'consent_mode' => 'none']);
    $this->assertSame('null', $consent());
  }

  /**
   * The service of Matomo wins over the category of statistics.
   */
  public function testConsentServiceDetection(): void {
    $resolve = function (string $setting, array $options): string {
      $services = $this->getMockBuilder(ConsentServices::class)
        ->setConstructorArgs([
          $this->container->get('module_handler'),
          $this->container->get('extension.list.module'),
          $this->container->get('entity_type.manager'),
          $this->container->get('config.factory'),
        ])
        ->onlyMethods(['options'])
        ->getMock();
      $services->expects($this->any())->method('options')->willReturn($options);
      return $services->resolve($setting, new CacheableMetadata());
    };

    $categories = ['eu_cookie_compliance:marketing' => 'M', 'eu_cookie_compliance:statistics' => 'S'];
    $this->assertSame('eu_cookie_compliance:statistics', $resolve('auto', $categories));
    $this->assertSame('klaro:matomo', $resolve('auto', $categories + ['klaro:matomo' => 'K']));
    $this->assertSame('eu_cookie_compliance:', $resolve('auto', ['eu_cookie_compliance:' => 'E']));
    $this->assertSame('', $resolve('auto', ['klaro:youtube' => 'Y']));
    $this->assertSame('eu_cookie_compliance:marketing', $resolve('eu_cookie_compliance:marketing', $categories));
    $this->assertSame('', $resolve('klaro:matomo', $categories));
    $this->assertSame('', $resolve('', $categories));
  }

  /**
   * The data of the user is added once the shared page has been cached.
   */
  public function testUserData(): void {
    $account = $this->createUser(['access content'], 'jane', FALSE, ['mail' => 'Jane.Doe@Gmail.com']);
    $this->setCurrentUser($account);
    $user_id = Crypt::hmacBase64((string) $account->id(), $this->container->get('private_key')->get() . Settings::getHashSalt());
    $email = hash('sha256', 'janedoe@gmail.com');

    $snippet = $this->snippet('/node/1');
    $this->assertStringNotContainsString('user_id', $snippet);
    $this->assertStringNotContainsString('user_data', $snippet);

    $this->configure(['user_id' => TRUE, 'user_data' => TRUE]);
    $this->assertStringContainsString('window._mtm.push({"user_id":"' . $user_id . '","user_data":{"sha256_email_address":"' . $email . '"}});', $this->snippet('/node/1'));
    $this->assertNotSame('', $this->pageContext('/node/1')['user_role']);

    $attachments = [];
    $this->container->get(PageHooks::class)->pageAttachments($attachments);
    $this->assertNotContains('user', $attachments['#cache']['contexts']);
    $this->assertStringNotContainsString($user_id, serialize($attachments));

    $this->configure(['method' => 'classic']);
    $snippet = $this->snippet('/node/1');
    $this->assertStringContainsString('_paq.push(["setUserId","' . $user_id . '"]);', $snippet);
    $this->assertStringNotContainsString($email, $snippet);
    $this->assertLessThan(strpos($snippet, 'trackPageView'), strpos($snippet, 'setUserId'));

    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertStringNotContainsString('setUserId', $this->snippet('/node/1'));
  }

  /**
   * Options of the classic code, the custom code comes last.
   */
  public function testClassicOptions(): void {
    $this->configure([
      'method' => 'classic',
      'do_not_track' => TRUE,
      'domains' => ['*.example.com'],
      'custom_code' => "_paq.push(['setDownloadClasses', 'doc']); // Documents",
      'message_types' => ['error'],
    ]);
    $snippet = $this->snippet('/user/register');
    $this->assertStringContainsString('_paq.push(["setDoNotTrack",true]);', $snippet);
    $this->assertStringContainsString('_paq.push(["setDomains",["*.example.com"]]);_paq.push(["enableCrossDomainLinking"]);', $snippet);
    $this->assertStringContainsString("\n_paq.push(['setDownloadClasses', 'doc']); // Documents\n_paq.push([\"trackPageView\"]);", $snippet);
    $settings = $this->drupalSettings('/user/register');
    $this->assertSame('_paq', $settings['contact']);
    $this->assertSame(['queue' => '_paq', 'types' => ['error']], $settings['messages']);
  }

  /**
   * A missing or forbidden page is an error in Matomo.
   */
  public function testErrorPages(): void {
    $this->assertStringContainsString('window._mtm.push({"event":"error_404"});', $this->snippet('/missing'));
    $this->assertStringNotContainsString('error_404"}', $this->snippet('/user/register'));

    $this->assertStringContainsString('window._mtm.push({"event":"error_403"});', $this->snippet('/user/1'));

    $this->configure(['method' => 'classic']);
    $this->assertStringContainsString('["trackEvent","Error","Error 403","error_403"]', $this->snippet('/user/1'));
    $snippet = $this->snippet('/missing');
    $this->assertStringContainsString("'404/URL = '", $snippet);
    $this->assertStringContainsString('_paq.push(["trackPageView"]);_paq.push(["trackEvent","Error","Error 404","error_404"]);', $snippet);

    $this->configure(['method' => 'classic', 'error_pages' => FALSE]);
    $this->assertStringNotContainsString('404', $this->snippet('/missing'));
  }

  /**
   * A change of the settings reaches the pages that are already cached.
   */
  public function testCacheability(): void {
    $attachments = ['#cache' => ['tags' => ['kept']]];
    $this->configure(['method' => 'disabled']);
    $this->container->get(PageHooks::class)->pageAttachments($attachments);
    $this->assertContains('config:matomo_site_kit.settings', $attachments['#cache']['tags']);
    $this->assertContains('kept', $attachments['#cache']['tags']);

    // The parameters of campaigns must not multiply the cached pages.
    $attachments = [];
    $this->configure(['method' => 'classic']);
    $this->container->get(PageHooks::class)->pageAttachments($attachments);
    $this->assertNotContains('url.query_args', $attachments['#cache']['contexts']);
  }

  /**
   * The Content Security Policy module allows what this one loads.
   */
  public function testContentSecurityPolicy(): void {
    if (!$this->container->get('extension.list.module')->exists('csp')) {
      $this->markTestSkipped('The Content Security Policy module is not available.');
    }
    $this->enableModules(['csp']);
    $subscriber = $this->container->get('matomo_site_kit.csp_subscriber');
    $policy = function (array $attachments) use ($subscriber): string {
      $policy = new Csp();
      $policy->setDirective('script-src', [Csp::POLICY_SELF]);
      $response = (new HtmlResponse())->setAttachments($attachments);
      $subscriber->onPolicyAlter(new PolicyAlterEvent($policy, $response));
      return $policy->getHeaderValue();
    };

    $this->assertStringNotContainsString('matomo', $policy([]));
    $this->configure(['method' => 'server']);
    $opt_out = $policy(['drupalSettings' => ['matomoSiteKit' => ['optOut' => TRUE]]]);
    $this->assertStringContainsString("script-src 'self' https://matomo.example.com", $opt_out);
    $code = $policy(['html_head' => [[['#value' => 'x'], 'matomo_site_kit']]]);
    $this->assertStringContainsString(Csp::calculateHash('x'), $code);
  }

}
