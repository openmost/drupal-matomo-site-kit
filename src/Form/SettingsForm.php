<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Form;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Ajax\MessageCommand;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\RedundantEditableConfigNamesTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\matomo_site_kit\ConsentServices;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\PageContextBuilder;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\user\RoleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings of Matomo Site Kit.
 */
class SettingsForm extends ConfigFormBase {

  use RedundantEditableConfigNamesTrait;

  /**
   * The connection to the Matomo instance.
   */
  protected MatomoConnection $connection;

  /**
   * The effective settings, overrides included.
   */
  protected TrackingSettings $settings;

  /**
   * The page context builder, which knows the available values.
   */
  protected PageContextBuilder $contextBuilder;

  /**
   * The choices of the cookie banner.
   */
  protected ConsentServices $consentServices;

  /**
   * The module handler.
   */
  protected ModuleHandlerInterface $moduleHandler;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->connection = $container->get(MatomoConnection::class);
    $form->settings = $container->get(TrackingSettings::class);
    $form->consentServices = $container->get(ConsentServices::class);
    $form->moduleHandler = $container->get('module_handler');
    $form->contextBuilder = $container->get(PageContextBuilder::class);
    $form->entityTypeManager = $container->get('entity_type.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'matomo_site_kit_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $method = ':input[name="method"]';
    $tag_manager = [$method => ['value' => TrackingSettings::METHOD_TAG_MANAGER]];
    $classic = [$method => ['value' => TrackingSettings::METHOD_CLASSIC]];
    $server = [$method => ['value' => TrackingSettings::METHOD_SERVER]];
    $classic_or_server = [
      $method => [
        ['value' => TrackingSettings::METHOD_CLASSIC],
        ['value' => TrackingSettings::METHOD_SERVER],
      ],
    ];
    $tag_manager_or_disabled = [
      $method => [
        ['value' => TrackingSettings::METHOD_TAG_MANAGER],
        ['value' => TrackingSettings::METHOD_DISABLED],
      ],
    ];
    $not_server = [$method => ['!value' => TrackingSettings::METHOD_SERVER]];

    $form['connection'] = [
      '#type' => 'details',
      '#title' => $this->t('Connection'),
      '#open' => TRUE,
    ];
    $form['connection']['host'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Matomo URL'),
      '#description' => $this->t('Address of your Matomo On-Premise or Matomo Cloud instance.'),
      '#placeholder' => 'https://matomo.example.com',
      '#required' => TRUE,
      '#config_target' => $this->target('host', NULL, [TrackingSettings::class, 'normalizeHost']),
    ];
    $form['connection']['method'] = [
      '#type' => 'radios',
      '#title' => $this->t('Tracking method'),
      '#options' => [
        TrackingSettings::METHOD_DISABLED => $this->t('Disable tracking'),
        TrackingSettings::METHOD_CLASSIC => $this->t('Classic tracking code'),
        TrackingSettings::METHOD_TAG_MANAGER => $this->t('Matomo Tag Manager (recommended)'),
        TrackingSettings::METHOD_SERVER => $this->t('Server-side (PHP)'),
      ],
      TrackingSettings::METHOD_DISABLED => [
        '#description' => $this->t('Sends nothing to Matomo and keeps your settings. Reports and annotations still work.'),
      ],
      TrackingSettings::METHOD_CLASSIC => [
        '#description' => $this->t('Tracks page views, downloads and outlinks without a container.'),
      ],
      TrackingSettings::METHOD_TAG_MANAGER => [
        '#description' => $this->t('Loads your container and fills its dataLayer. Tags, consent and goals are managed in Matomo.'),
      ],
      TrackingSettings::METHOD_SERVER => [
        '#description' => $this->t('Drupal sends page views to Matomo. No script, no cookie, nothing for ad blockers to block, but no downloads nor outlinks. Pages served by Varnish or a CDN are not counted.'),
      ],
      '#config_target' => 'matomo_site_kit.settings:method',
    ];
    $form['connection']['container_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Container'),
      '#description' => $this->t('Container ID, script URL or the whole embed code. Paste the code of a staging environment to load that environment.'),
      '#maxlength' => 2048,
      '#states' => ['visible' => $tag_manager, 'required' => $tag_manager],
      '#config_target' => $this->target('container_id', NULL, [TrackingSettings::class, 'normalizeContainerId']),
    ];
    $form['connection']['site_id'] = [
      '#type' => 'number',
      '#title' => $this->t('Site ID'),
      '#description' => $this->t('In Matomo: Administration > Websites > Manage.'),
      '#min' => 1,
      '#states' => ['visible' => $classic_or_server, 'required' => $classic_or_server],
      '#config_target' => $this->target('site_id', [self::class, 'zeroToNull'], [self::class, 'toInteger']),
    ];
    $form['connection']['server_token'] = $this->tokenElement($this->t('Matomo needs it to accept the IP address of your visitors. Create it with a user that has write access to the site.'));
    $form['connection']['server_token']['#states'] = ['visible' => $server];
    if (!$this->connection->hasToken()) {
      $form['connection']['server_token']['#states']['required'] = $server;
    }

    $form['connection']['test'] = [
      '#type' => 'button',
      '#value' => $this->t('Test the connection'),
      '#name' => 'test_connection',
      '#validate' => ['::skipValidation'],
      '#limit_validation_errors' => [],
      '#attributes' => ['class' => ['button--small']],
      '#ajax' => [
        'callback' => '::testConnection',
        'progress' => ['type' => 'throbber', 'message' => $this->t('Calling Matomo…')],
      ],
      '#states' => ['enabled' => [':input[name="host"]' => ['filled' => TRUE]]],
    ];
    $form['connection']['test_result'] = [
      '#type' => 'container',
      '#attributes' => ['id' => 'matomo-site-kit-connection'],
    ];

    // The tabs below are the ones of the selected method.
    $form['#attributes']['class'][] = 'matomo-site-kit-settings';
    $form['#attached']['library'][] = 'matomo_site_kit/settings';
    $form['tabs'] = [
      '#type' => 'vertical_tabs',
      '#title' => $this->t('Options'),
    ];

    $form['datalayer'] = [
      '#type' => 'details',
      '#title' => $this->t('dataLayer'),
      '#group' => 'tabs',
      '#attributes' => $this->tabFor(TrackingSettings::METHOD_TAG_MANAGER),
      '#tree' => TRUE,
    ];
    $form['datalayer']['name'] = [
      '#type' => 'radios',
      '#title' => $this->t('Name'),
      '#options' => [
        '_mtm' => $this->t('_mtm'),
        'dataLayer' => $this->t('dataLayer'),
      ],
      '_mtm' => [
        '#description' => $this->t('The dataLayer of Matomo Tag Manager.'),
      ],
      'dataLayer' => [
        '#description' => $this->t('Shared with Google Tag Manager. Matomo reads it when the container starts. For later events, turn on "Actively synchronise from the Google Tag Manager data layer" in the container.'),
      ],
      '#config_target' => 'matomo_site_kit.settings:datalayer.name',
    ];
    $form['datalayer']['page_context'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Expose page context'),
      '#description' => $this->describe($this->t('Pushed on every page before the container starts, with one key per vocabulary. Send the values to custom dimensions from the container.'), [
        'page_type' => 'article',
        'content_type' => 'Article',
        'content_id' => 42,
        'content_title' => 'A new tram line',
        'content_path' => '/news/new-tram-line',
        'content_published' => '2026-01-15',
        'content_updated' => '2026-02-03',
        'tags' => 'Transport, Housing',
        'locale' => 'en',
        'user_login_status' => 'logged_out',
      ]),
      '#config_target' => 'matomo_site_kit.settings:datalayer.page_context',
    ];
    $form['datalayer']['config'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Expose Matomo configuration'),
      '#description' => $this->describe($this->t("One container can then serve several sites. The environment is set in settings.php, in \$settings['matomo_site_kit.environment'], or announced by the hosting platform."), [
        'matomo' => [
          'host' => $this->settings->host() ?: 'https://matomo.example.com',
          'site_id' => $this->settings->siteId() ?: 1,
          'container_id' => $this->settings->containerId() ?: 'abcd1234',
        ],
        'drupal' => ['environment' => $this->settings->environment()],
      ]),
      '#config_target' => 'matomo_site_kit.settings:datalayer.config',
    ];
    $form['datalayer']['forms'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Form submissions'),
      '#description' => $this->describe($this->t('Pushed when a form is sent, never with what visitors typed. Forms submitted in Ajax are not included.'), [
        'event' => 'form_submit',
        'form_id' => 'contact_message_feedback_form',
        'form_name' => 'Contact us',
        'form_submit_text' => 'Send message',
      ]),
      '#config_target' => 'matomo_site_kit.settings:datalayer.forms',
    ];

    $form['dimensions'] = [
      '#type' => 'details',
      '#title' => $this->t('Custom dimensions'),
      '#group' => 'tabs',
      '#attributes' => $this->tabFor(TrackingSettings::METHOD_CLASSIC, TrackingSettings::METHOD_SERVER),
    ] + $this->dimensionsElement($form_state);

    $tracking_tab = $this->tabFor(TrackingSettings::METHOD_TAG_MANAGER, TrackingSettings::METHOD_CLASSIC, TrackingSettings::METHOD_SERVER);
    $form['features'] = [
      '#type' => 'details',
      '#title' => $this->t('Measurement'),
      '#group' => 'tabs',
      '#attributes' => $tracking_tab,
    ];
    $form['features']['site_search'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Site search'),
      '#description' => $this->t('Keyword, category and number of results of the core search pages and of Views pages with a full text filter, Search API included.'),
      '#config_target' => 'matomo_site_kit.settings:site_search',
    ];
    $form['features']['site_search_target'] = [
      '#type' => 'radios',
      '#title' => $this->t('Send site search to'),
      '#options' => [
        'tracker' => $this->t('The Matomo tracker (recommended)'),
        'datalayer' => $this->t('The dataLayer'),
      ],
      'tracker' => [
        '#description' => $this->t('Calls _paq.push(["trackSiteSearch"]) once the container has started its tracker. Fills the Site Search reports without any tag. To avoid a page view next to each search, block your page view tag when page_type is "search".'),
      ],
      'datalayer' => [
        '#description' => $this->describe($this->t('For your own tags.'), [
          'event' => 'search',
          'search_term' => 'tram',
          'search_category' => 'general',
          'search_total' => 12,
        ]),
      ],
      '#states' => ['visible' => $tag_manager + [':input[name="site_search"]' => ['checked' => TRUE]]],
      '#config_target' => 'matomo_site_kit.settings:site_search_target',
    ];
    $form['features']['account_events'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Logins, logouts and registrations'),
      '#description' => $this->describe(
        $this->t('One event on the page that follows: login, logout or sign_up.'),
        ['event' => 'login'],
        ['Auth', 'Login', 'login'],
      ),
      '#config_target' => 'matomo_site_kit.settings:account_events',
    ];
    $form['features']['form_events'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Webforms and contact forms'),
      '#description' => $this->describe($this->t('One event per form that Drupal has accepted: webform_submit or contact_form_submit. Webforms submitted in Ajax are included.'), [
        'event' => 'webform_submit',
        'form_id' => 'newsletter',
        'form_name' => 'Newsletter',
      ], ['Forms', 'Webform submit', 'webform_submit']),
      '#access' => $this->moduleHandler->moduleExists('webform') || $this->moduleHandler->moduleExists('contact'),
      '#config_target' => 'matomo_site_kit.settings:form_events',
    ];
    $form['features']['contact_links'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Email and phone links'),
      '#description' => $this->describe(
        $this->t('One event per click: click_email or click_phone. The address is not sent.'),
        ['event' => 'click_email'],
        ['Contact', 'Click email', 'click_email'],
      ),
      '#states' => ['visible' => $not_server],
      '#config_target' => 'matomo_site_kit.settings:contact_links',
    ];
    $form['features']['error_pages'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('403 and 404 pages'),
      '#description' => $this->describe(
        $this->t('One event per missing page, and per page that the visitor may not see. Without Tag Manager, the page title also holds its address and the page that links to it.'),
        ['event' => 'error_404'],
        ['Error', 'Error 404', 'error_404'],
      ),
      '#config_target' => 'matomo_site_kit.settings:error_pages',
    ];
    $form['features']['message_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Drupal messages'),
      '#description' => $this->describe($this->t('One event per message shown to visitors. Messages may hold what they typed, so their text only goes to the dataLayer.'), [
        'event' => 'view_error_message',
        'message_text' => 'Email field is required.',
      ], ['Messages', 'View error message', 'view_error_message']),
      '#options' => [
        'error' => $this->t('Errors'),
        'warning' => $this->t('Warnings'),
        'status' => $this->t('Confirmations'),
      ],
      '#states' => ['visible' => $not_server],
      '#config_target' => $this->target('message_types', NULL, [self::class, 'checkedValues']),
    ];
    $form['features']['ai_chatbots'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('AI chatbots'),
      '#description' => $this->t('Records the pages ChatGPT, Claude, Perplexity, Gemini or Mistral read to answer their users, cached pages included. Needs Matomo 5.7 or later.'),
      '#config_target' => 'matomo_site_kit.settings:ai_chatbots',
    ];
    $form['features']['heartbeat_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Heartbeat timer'),
      '#description' => $this->t('Measures the time spent on the last page of a visit.'),
      '#default_value' => (bool) $this->settings->get('heartbeat'),
      '#states' => ['visible' => $classic],
    ];
    $form['features']['heartbeat'] = [
      '#type' => 'number',
      '#title' => $this->t('Heartbeat delay'),
      '#description' => $this->t('Matomo recommends 15 seconds.'),
      '#field_suffix' => $this->t('seconds'),
      '#min' => 1,
      '#max' => 3600,
      '#states' => ['visible' => $classic + [':input[name="heartbeat_enabled"]' => ['checked' => TRUE]]],
      '#config_target' => $this->target('heartbeat', [self::class, 'heartbeatDelay'], [self::class, 'toInteger']),
    ];
    $form['features']['domains'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Domains of the same site'),
      '#description' => $this->t('One per line, such as www.example.com or *.example.com. Visits continue from one domain to the other, and their links are not outlinks.'),
      '#rows' => 3,
      '#states' => ['visible' => $classic],
      '#config_target' => $this->target('domains', [self::class, 'linesToText'], [self::class, 'textToLines']),
    ];
    $form['features']['custom_code'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Custom code'),
      '#description' => $this->t('JavaScript added right before trackPageView. An error in it stops the tracking, so check the console of your browser.'),
      '#placeholder' => "_paq.push(['setDownloadClasses', 'download']);",
      '#rows' => 5,
      '#attributes' => ['class' => ['matomo-site-kit-code'], 'spellcheck' => 'false'],
      '#access' => $this->currentUser()->hasPermission('add matomo site kit code'),
      '#states' => ['visible' => $classic],
      '#config_target' => $this->target('custom_code', NULL, [self::class, 'normalizeCode']),
    ];
    $form['privacy'] = [
      '#type' => 'details',
      '#title' => $this->t('Privacy'),
      '#group' => 'tabs',
      '#attributes' => $tracking_tab,
    ];
    $form['privacy']['consent_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Consent'),
      '#options' => [
        'none' => $this->t('Track without waiting for consent'),
        'disable_cookies' => $this->t('Track without cookies'),
        'hybrid' => $this->t('Track, and wait for consent to collect all the data'),
        'require_cookie_consent' => $this->t('Wait for consent to set cookies'),
        'require_consent' => $this->t('Wait for consent to track'),
      ],
      '#states' => ['visible' => $classic],
      '#config_target' => 'matomo_site_kit.settings:consent_mode',
      'hybrid' => [
        '#description' => $this->t('Hybrid tracking: without consent, Matomo keeps less data, without the campaign name or the User ID. Needs Matomo Cloud or Matomo 6.1, with hybrid tracking turned on in the privacy settings of Matomo.'),
      ],
    ];
    $consent_services = $this->consentServices->options();
    $consent_auto = $consent_services[$this->consentServices->resolve(ConsentServices::AUTO, new CacheableMetadata())] ?? $this->t('not found');
    $consent_mode = ':input[name="consent_mode"]';
    $form['privacy']['consent_service'] = [
      '#type' => 'select',
      '#title' => $this->t('Cookie banner'),
      '#description' => [
        'text' => ['#markup' => $this->t('Choice of your banner that applies to Matomo.')],
        'tag_manager' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['js-form-wrapper']],
          '#states' => ['visible' => $tag_manager],
          'text' => ['#markup' => $this->t('Pushes a cmp_consent_granted or cmp_consent_denied event on each page, and when the choice changes.')],
        ],
      ],
      '#options' => [
        ConsentServices::AUTO => $this->t('Automatic (@choice)', ['@choice' => $consent_auto]),
      ] + $consent_services,
      '#empty_option' => $this->t('- None -'),
      '#empty_value' => '',
      '#access' => (bool) $consent_services,
      '#states' => [
        'visible' => [
          $tag_manager,
          'or',
          $classic + [$consent_mode => ['value' => 'require_consent']],
          'or',
          $classic + [$consent_mode => ['value' => 'require_cookie_consent']],
          'or',
          $classic + [$consent_mode => ['value' => 'hybrid']],
        ],
      ],
      '#config_target' => 'matomo_site_kit.settings:consent_service',
    ];
    $form['privacy']['do_not_track'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Do Not Track'),
      '#description' => $this->t('Ignores visitors whose browser asks not to be tracked. Few browsers still offer this setting.'),
      '#states' => ['visible' => $classic_or_server],
      '#config_target' => 'matomo_site_kit.settings:do_not_track',
    ];
    $form['privacy']['user_id'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('User ID'),
      '#description' => $this->t('Identifies logged in users by a hash of their account ID.'),
      '#config_target' => 'matomo_site_kit.settings:user_id',
    ];
    $form['privacy']['user_id_tag_manager'] = [
      '#type' => 'container',
      'text' => $this->describe($this->t('Use user_id in the Matomo Configuration variable of the container.'), [
        'user_id' => 'fUJ0cTq3…',
        'user_role' => 'editor',
      ]),
      '#states' => ['visible' => $tag_manager + [':input[name="user_id"]' => ['checked' => TRUE]]],
    ];
    $form['privacy']['user_data'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('User-provided data'),
      '#description' => $this->describe($this->t('Email address of logged in users, in the format of Google Ads enhanced conversions. This is personal data, even hashed: only use it in tags that wait for consent, and never in Matomo.'), [
        'user_data' => ['sha256_email_address' => 'b4c9a289323b21a0…'],
      ]),
      '#states' => ['visible' => $tag_manager],
      '#config_target' => 'matomo_site_kit.settings:user_data',
    ];
    $form['privacy']['opt_out'] = [
      '#type' => 'container',
      'text' => ['#markup' => $this->t('Visitors object to tracking with the "Matomo opt-out" block. Place it on your privacy page.')],
    ];
    if ($this->moduleHandler->moduleExists('block')) {
      $url = Url::fromRoute('block.admin_add', [
        'plugin_id' => 'matomo_site_kit_opt_out',
        'theme' => $this->config('system.theme')->get('default'),
      ]);
      $form['privacy']['opt_out']['link'] = [
        '#type' => 'link',
        '#title' => $this->t('Place the opt-out block'),
        '#url' => $url,
        '#access' => $url->access($this->currentUser(), TRUE),
        '#attributes' => ['class' => ['button', 'button--small']],
        '#prefix' => '<div>',
        '#suffix' => '</div>',
      ];
    }

    $form['exclusions'] = [
      '#type' => 'details',
      '#title' => $this->t('Exclusions'),
      '#group' => 'tabs',
      '#attributes' => $tracking_tab,
    ];
    $form['exclusions']['excluded_roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Roles that are not tracked'),
      '#options' => array_map(
        static fn (EntityInterface $role): string => (string) $role->label(),
        array_diff_key($this->entityTypeManager->getStorage('user_role')->loadMultiple(), [RoleInterface::ANONYMOUS_ID => TRUE]),
      ),
      '#config_target' => $this->target('excluded_roles', NULL, [self::class, 'checkedValues']),
    ];
    $form['exclusions']['excluded_paths'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Paths that are not tracked'),
      '#description' => $this->t('One path per line, * is a wildcard. Administration pages and one-time login links are never tracked.'),
      '#rows' => 4,
      '#config_target' => $this->target('excluded_paths', [self::class, 'linesToText'], [self::class, 'textToLines']),
    ];

    $form['reports'] = [
      '#type' => 'details',
      '#title' => $this->t('Reports in Drupal'),
      '#group' => 'tabs',
    ];
    $report_url = Url::fromRoute('matomo_site_kit.report');
    $form['reports']['link'] = [
      '#type' => 'link',
      '#title' => $this->t('See the reports'),
      '#url' => $report_url,
      '#access' => $this->connection->canReport() && $report_url->access($this->currentUser()),
      '#attributes' => ['class' => ['button', 'button--small']],
    ];
    // The site ID and the token have one value, shown where each method needs
    // it.
    $form['reports']['reports_site_id'] = [
      '#type' => 'number',
      '#title' => $this->t('Site ID'),
      '#description' => $this->t('Site whose figures are shown. With Tag Manager, it is also used to track AI chatbots and is read in the container when left empty.'),
      '#min' => 1,
      '#default_value' => self::zeroToNull($this->settings->siteId()),
      '#states' => ['visible' => $tag_manager_or_disabled],
    ];
    $form['reports']['token'] = $this->tokenElement($this->t('Shows Matomo figures in Reports and on each content. Create it with a user that only has view access.'));
    $form['reports']['token']['#states'] = ['visible' => $not_server];
    $form['reports']['server'] = [
      '#type' => 'container',
      'text' => ['#markup' => $this->t('Reports use the site ID and the auth token of the connection.')],
      '#states' => ['visible' => $server],
    ];
    if ($this->connection->hasToken() && !$this->connection->isTokenOverridden()) {
      $form['reports']['token_delete'] = [
        '#type' => 'submit',
        '#value' => $this->t('Delete the token'),
        '#name' => 'token_delete',
        '#validate' => ['::skipValidation'],
        '#submit' => ['::deleteToken'],
        '#limit_validation_errors' => [],
        '#attributes' => ['class' => ['button--small', 'button--danger']],
        '#states' => ['visible' => $not_server],
      ];
    }

    if ($this->entityTypeManager->hasDefinition('node_type')) {
      $form['annotations'] = [
        '#type' => 'details',
        '#title' => $this->t('Annotations'),
        '#group' => 'tabs',
        '#tree' => TRUE,
      ];
      $form['annotations']['content_types'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Annotate the Matomo graphs when this content is published'),
        '#description' => $this->t('Needs the site ID and the auth token.'),
        '#options' => array_map(
          static fn (EntityInterface $type): string => (string) $type->label(),
          $this->entityTypeManager->getStorage('node_type')->loadMultiple(),
        ),
        '#config_target' => $this->target('annotations.content_types', NULL, [self::class, 'checkedValues']),
      ];
      $form['annotations']['format'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Text'),
        '#description' => $this->t('Available values: {content_type}, {title}, {url}, {author}.'),
        '#config_target' => 'matomo_site_kit.settings:annotations.format',
      ];
    }

    $this->summarize($form);
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $method = $form_state->getValue('method');
    $uses_site_id = in_array($method, [TrackingSettings::METHOD_CLASSIC, TrackingSettings::METHOD_SERVER], TRUE);
    if (!$uses_site_id) {
      $form_state->setValue('site_id', $form_state->getValue('reports_site_id'));
    }
    if (!$form_state->getValue('heartbeat_enabled')) {
      $form_state->setValue('heartbeat', 0);
    }
    parent::validateForm($form, $form_state);

    if ($method === TrackingSettings::METHOD_TAG_MANAGER) {
      if (trim((string) $form_state->getValue('container_id')) === '') {
        $form_state->setErrorByName('container_id', $this->t('Enter the container to load.'));
      }
    }
    if (!$uses_site_id) {
      return;
    }
    $form_state->set('dimensions', $this->submittedDimensions($form_state));
    if ((int) $form_state->getValue('site_id') < 1) {
      $form_state->setErrorByName('site_id', $this->t('Enter the site ID.'));
    }
    $has_token = $this->connection->isTokenOverridden() || ($this->connection->hasToken() && !$this->hostChanges($form_state));
    if ($method === TrackingSettings::METHOD_SERVER && !$has_token && $this->submittedToken($form_state) === '') {
      $form_state->setErrorByName('server_token', $this->t('Enter the auth token.'));
    }
  }

  /**
   * Whether the form replaces the saved Matomo instance by another one.
   */
  protected function hostChanges(FormStateInterface $form_state): bool {
    // The editable object already holds the submitted values.
    $saved = (string) $this->configFactory()->getEditable('matomo_site_kit.settings')->getOriginal('host', FALSE);
    return $saved !== '' && TrackingSettings::normalizeHost((string) $form_state->getValue('host')) !== TrackingSettings::normalizeHost($saved);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $token = $this->submittedToken($form_state);
    // Another instance must not receive the token of the previous one.
    if ($this->hostChanges($form_state) && $this->connection->hasToken()) {
      $this->connection->deleteToken();
      if ($token === '' && !$this->connection->isTokenOverridden()) {
        $this->messenger()->addWarning($this->t('The auth token of the previous Matomo instance was deleted. Enter one for this instance.'));
      }
    }
    parent::submitForm($form, $form_state);

    // The other methods hide the rows and leave the saved ones alone.
    if ($form_state->has('dimensions')) {
      $this->configFactory()->getEditable('matomo_site_kit.settings')
        ->set('custom_dimensions', $form_state->get('dimensions'))
        ->save();
    }
    if (!$this->settings->isDisabled()) {
      $this->checkScript();
    }

    if ($token !== '') {
      $this->connection->setToken($token);
      $this->checkToken();
    }
  }

  /**
   * Describes an option, with a sample of what it sends.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The description.
   * @param array $push
   *   Object pushed to the dataLayer.
   * @param string[] $event
   *   Category, action and name of the event without Tag Manager, if any.
   */
  protected function describe(TranslatableMarkup $text, array $push, array $event = []): array {
    $samples = [TrackingSettings::METHOD_TAG_MANAGER => json_encode($push, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    if ($event) {
      $samples[TrackingSettings::METHOD_CLASSIC] = json_encode(array_combine(['category', 'action', 'name'], $event), JSON_PRETTY_PRINT);
    }

    $build = ['text' => ['#markup' => $text]];
    foreach ($samples as $method => $sample) {
      $methods = $method === TrackingSettings::METHOD_CLASSIC ? [$method, TrackingSettings::METHOD_SERVER] : [$method];
      $build[$method] = [
        '#type' => 'container',
        // Without this class, the states apply to the whole option.
        '#attributes' => ['class' => ['js-form-wrapper']],
        '#states' => ['visible' => [':input[name="method"]' => array_map(static fn (string $value): array => ['value' => $value], $methods)]],
        'code' => [
          '#type' => 'html_tag',
          '#tag' => 'pre',
          '#attributes' => ['class' => ['matomo-site-kit-sample']],
          'sample' => ['#plain_text' => $sample],
        ],
      ];
    }
    return $build;
  }

  /**
   * Names the options, so that each tab lists the ones in use under its title.
   */
  protected function summarize(array &$form): void {
    $names = [
      'datalayer' => [
        'page_context' => $this->t('Page context'),
        'config' => $this->t('Configuration'),
        'forms' => $this->t('Forms'),
      ],
      'features' => [
        'site_search' => $this->t('Site search'),
        'account_events' => $this->t('Accounts'),
        'form_events' => $this->t('Webforms and contact forms'),
        'contact_links' => $this->t('Contact links'),
        'error_pages' => $this->t('403 and 404 pages'),
        'message_types' => $this->t('Messages'),
        'ai_chatbots' => $this->t('AI chatbots'),
        'heartbeat_enabled' => $this->t('Heartbeat timer'),
        'domains' => $this->t('Domains'),
        'custom_code' => $this->t('Custom code'),
      ],
      'privacy' => [
        'consent_service' => $this->t('Cookie banner'),
        'do_not_track' => $this->t('Do Not Track'),
        'user_id' => $this->t('User ID'),
        'user_data' => $this->t('User-provided data'),
      ],
      'exclusions' => [
        'excluded_roles' => $this->t('Roles'),
        'excluded_paths' => $this->t('Paths'),
      ],
      'annotations' => [
        'content_types' => $this->t('On'),
      ],
    ];
    foreach ($names as $tab => $options) {
      foreach (array_intersect_key($options, $form[$tab] ?? []) as $option => $name) {
        $form[$tab][$option]['#attributes']['data-matomo-site-kit-summary'] = $name;
      }
    }
    $form['reports']['#attributes']['data-matomo-site-kit-state'] = $this->connection->canReport() ? $this->t('Connected') : $this->t('Not connected');
  }

  /**
   * Attributes of a tab shown for some tracking methods only.
   */
  protected function tabFor(string ...$methods): array {
    return ['data-matomo-site-kit-methods' => implode(' ', $methods)];
  }

  /**
   * Loads the script that visitors will load.
   *
   * A server that cannot reach Matomo may still serve visitors who can, so
   * this warns and never blocks.
   */
  protected function checkScript(): void {
    $script = $this->connection->fetchScript($this->settings->scriptUrl());
    if ($script === NULL) {
      $this->messenger()->addWarning($this->t('Drupal could not load @url. Check the URL and, with Tag Manager, that the container is published.', ['@url' => $this->settings->scriptUrl()]));
    }
    elseif ($this->settings->usesTagManager()) {
      $this->checkContainerSite(TrackingSettings::extractSiteId($script));
    }
  }

  /**
   * The token typed in the field that the tracking method shows.
   */
  protected function submittedToken(FormStateInterface $form_state): string {
    $field = $form_state->getValue('method') === TrackingSettings::METHOD_SERVER ? 'server_token' : 'token';
    return trim((string) $form_state->getValue($field));
  }

  /**
   * Compares the site of the container with the saved one, or saves it.
   */
  protected function checkContainerSite(int $container_site_id): void {
    $site_id = $this->settings->siteId();
    if ($container_site_id === 0 || $container_site_id === $site_id) {
      return;
    }
    if ($site_id > 0) {
      $this->messenger()->addWarning($this->t('The container belongs to site @container, but reports use site @site.', [
        '@container' => $container_site_id,
        '@site' => $site_id,
      ]));
      return;
    }
    $this->configFactory()->getEditable('matomo_site_kit.settings')->set('site_id', $container_site_id)->save();
    $this->messenger()->addStatus($this->t('The site ID, @site, was read in the container.', ['@site' => $container_site_id]));
  }

  /**
   * Tells at once whether a new token gives access to the site.
   */
  protected function checkToken(): void {
    if (!$this->connection->canReport()) {
      return;
    }
    [$type, $message] = $this->testToken($this->settings->host(), $this->connection->token(), $this->settings->siteId());
    $this->messenger()->addMessage($message, $type);
  }

  /**
   * Tells whether a token gives access to a site.
   *
   * @return array{string, \Drupal\Core\StringTranslation\TranslatableMarkup}
   *   Type and text of the message.
   */
  protected function testToken(string $host, #[\SensitiveParameter] string $token, int $site_id): array {
    $name = $this->connection->siteName($host, $token, $site_id);
    return $name === NULL
      ? ['warning', $this->t('Matomo refused the auth token for site @site.', ['@site' => $site_id])]
      : ['status', $this->t('Connected to the Matomo site %name.', ['%name' => $name])];
  }

  /**
   * Ajax callback that tests what is typed, and saves nothing.
   */
  public function testConnection(array &$form, FormStateInterface $form_state): AjaxResponse {
    $input = array_map('trim', array_filter($form_state->getUserInput(), is_string(...)));
    $input += [
      'host' => '',
      'method' => '',
      'container_id' => '',
      'site_id' => '',
      'reports_site_id' => '',
      'token' => '',
      'server_token' => '',
    ];
    $response = new AjaxResponse();
    $clear = TRUE;
    $show = static function (string $type, TranslatableMarkup $message) use ($response, &$clear): void {
      $response->addCommand(new MessageCommand((string) $message, '#matomo-site-kit-connection', ['type' => $type], $clear));
      $clear = FALSE;
    };

    $host = TrackingSettings::normalizeHost($input['host']);
    if (!UrlHelper::isValid($host, TRUE)) {
      $show('error', $this->t('Enter the URL of your Matomo instance.'));
      return $response;
    }
    $response->addCommand(new InvokeCommand('[name="host"]', 'val', [$host]));

    $tag_manager = $input['method'] === TrackingSettings::METHOD_TAG_MANAGER;
    $container_id = $tag_manager ? TrackingSettings::normalizeContainerId($input['container_id']) : '';
    $url = TrackingSettings::buildScriptUrl($host, $container_id ?: NULL);
    $script = $this->connection->fetchScript($url);
    if ($script === NULL) {
      $show('error', $this->t('Drupal could not load @url. Check the URL and, with Tag Manager, that the container is published.', ['@url' => $url]));
    }
    else {
      $show('status', $this->t('@url is available.', ['@url' => $url]));
    }

    $server = $input['method'] === TrackingSettings::METHOD_SERVER;
    $token = $input[$server ? 'server_token' : 'token'];
    // The saved token is only for the saved instance.
    if ($token === '' && $host === $this->settings->host()) {
      $token = $this->connection->token();
    }
    $uses_site_id = $server || $input['method'] === TrackingSettings::METHOD_CLASSIC;
    $site_id = (int) $input[$uses_site_id ? 'site_id' : 'reports_site_id'] ?: TrackingSettings::extractSiteId((string) $script);
    if ($token === '') {
      $show('warning', $this->t('Without an auth token for this instance, the access to the site was not tested.'));
    }
    elseif ($site_id < 1) {
      $show('warning', $this->t('Without a site ID, the auth token was not tested.'));
    }
    else {
      $show(...$this->testToken($host, $token, $site_id));
    }
    return $response;
  }

  /**
   * Builds a token field, which never shows the saved value.
   */
  protected function tokenElement(TranslatableMarkup $description): array {
    if ($this->connection->isTokenOverridden()) {
      $description = $this->t('The token is set in settings.php.');
    }
    elseif ($this->connection->hasToken()) {
      $description = $this->t('A token is saved. Enter a new one to replace it.');
    }
    // The end of the token is enough to recognize it in Matomo.
    $token = $this->connection->token();
    $placeholder = strlen($token) > 12 ? str_repeat('*', 28) . substr($token, -4) : str_repeat('*', strlen($token));
    return [
      // Browsers offer the account password in a password field.
      '#type' => 'textfield',
      '#title' => $this->t('Auth token'),
      '#description' => $description,
      '#maxlength' => 255,
      '#placeholder' => $placeholder,
      '#attributes' => [
        'autocomplete' => 'off',
        'spellcheck' => 'false',
        'data-1p-ignore' => 'true',
        'data-lpignore' => 'true',
      ],
      '#disabled' => $this->connection->isTokenOverridden(),
    ];
  }

  /**
   * Maps a form element to a setting whose value has another shape.
   */
  protected function target(string $property_path, ?callable $from_config, callable $to_config): ConfigTarget {
    return new ConfigTarget('matomo_site_kit.settings', $property_path, $from_config, $to_config);
  }

  /**
   * Shows an empty field rather than a site ID that does not exist.
   */
  public static function zeroToNull(?int $value): ?int {
    return $value ?: NULL;
  }

  /**
   * Proposes the usual delay when the heartbeat timer is off.
   */
  public static function heartbeatDelay(?int $value): int {
    return $value ?: 15;
  }

  /**
   * Casts a submitted number.
   */
  public static function toInteger(mixed $value): int {
    return (int) $value;
  }

  /**
   * Keeps the checked options.
   */
  public static function checkedValues(array $values): array {
    return array_values(array_filter($values));
  }

  /**
   * Cleans the custom code.
   */
  public static function normalizeCode(string $code): string {
    return trim(str_replace("\r\n", "\n", $code));
  }

  /**
   * Formats a list, one value per line.
   */
  public static function linesToText(?array $values): string {
    return implode("\n", $values ?? []);
  }

  /**
   * Reads a list, one value per line.
   */
  public static function textToLines(string $text): array {
    $lines = array_map('trim', preg_split('/\R/', $text));
    return array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
  }

  /**
   * Builds the repeatable rows that fill custom dimensions.
   */
  protected function dimensionsElement(FormStateInterface $form_state): array {
    $rows = $form_state->get('dimension_rows');
    if ($rows === NULL) {
      $rows = [];
      foreach ($this->configFactory()->getEditable('matomo_site_kit.settings')->get('custom_dimensions') ?? [] as $id => $key) {
        $rows[] = ['id' => $id, 'key' => $key];
      }
      $rows = $rows ?: [['id' => NULL, 'key' => '']];
      $form_state->set('dimension_rows', $rows);
    }

    // A saved key stays available when its vocabulary or module is gone.
    $keys = array_filter(array_column($rows, 'key'));
    $options = $this->contextBuilder->keys() + array_combine($keys, $keys);

    $element = [
      'help' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Create action scope dimensions in Matomo, then enter their ID here.'),
      ],
      'rows' => [
        '#type' => 'table',
        '#header' => [
          $this->t('Dimension ID'),
          $this->t('Value'),
          $this->t('Operations'),
        ],
        '#parents' => ['custom_dimensions'],
        '#empty' => $this->t('No custom dimension.'),
        '#prefix' => '<div id="matomo-site-kit-dimensions">',
        '#suffix' => '</div>',
      ],
      'add' => [
        '#type' => 'submit',
        '#value' => $this->t('Add a dimension'),
        '#name' => 'add_dimension',
        '#submit' => ['::addDimension'],
      ] + $this->rowButton(),
    ];
    foreach ($rows as $index => $row) {
      $element['rows'][$index] = [
        'id' => [
          '#type' => 'number',
          '#title' => $this->t('Dimension ID'),
          '#title_display' => 'invisible',
          '#min' => 1,
          '#default_value' => $row['id'],
        ],
        'key' => [
          '#type' => 'select',
          '#title' => $this->t('Value'),
          '#title_display' => 'invisible',
          '#options' => $options,
          '#empty_option' => $this->t('- Select -'),
          '#default_value' => $row['key'],
        ],
        'remove' => [
          '#type' => 'submit',
          '#value' => $this->t('Remove'),
          '#name' => 'remove_dimension_' . $index,
          '#row' => $index,
          '#submit' => ['::removeDimension'],
        ] + $this->rowButton(),
      ];
    }
    return $element;
  }

  /**
   * Properties of the buttons that only change the number of rows.
   */
  protected function rowButton(): array {
    return [
      '#validate' => ['::skipValidation'],
      '#limit_validation_errors' => [],
      '#attributes' => ['class' => ['button--small']],
      '#ajax' => [
        'callback' => '::dimensionRows',
        'wrapper' => 'matomo-site-kit-dimensions',
      ],
    ];
  }

  /**
   * Submit handler that deletes the token and saves nothing else.
   */
  public function deleteToken(): void {
    $this->connection->deleteToken();
    $this->messenger()->addStatus($this->t('The auth token was deleted from Drupal. Revoke it in Matomo if nothing else uses it.'));
  }

  /**
   * Validation handler of buttons that do not save the settings.
   */
  public function skipValidation(): void {}

  /**
   * Submit handler that adds a row.
   */
  public function addDimension(array &$form, FormStateInterface $form_state): void {
    $rows = $form_state->get('dimension_rows');
    $rows[] = ['id' => NULL, 'key' => ''];
    $form_state->set('dimension_rows', $rows)->setRebuild();
  }

  /**
   * Submit handler that removes a row, the others keep their index.
   */
  public function removeDimension(array &$form, FormStateInterface $form_state): void {
    $index = $form_state->getTriggeringElement()['#row'];
    $rows = $form_state->get('dimension_rows');
    unset($rows[$index]);
    $form_state->set('dimension_rows', $rows)->setRebuild();

    // Otherwise a row added later at this index shows the removed values.
    $input = $form_state->getUserInput();
    unset($input['custom_dimensions'][$index]);
    $form_state->setUserInput($input);
  }

  /**
   * Ajax callback that returns the rows.
   */
  public function dimensionRows(array &$form): array {
    return $form['dimensions']['rows'];
  }

  /**
   * Reads the rows, reporting those that are incomplete or repeated.
   *
   * @return array<int, string>
   *   Page context keys, keyed by dimension ID.
   */
  protected function submittedDimensions(FormStateInterface $form_state): array {
    $dimensions = [];
    foreach ($form_state->getValue('custom_dimensions') ?: [] as $index => $row) {
      $id = (int) $row['id'];
      $key = (string) $row['key'];
      if ($id === 0 && $key === '') {
        continue;
      }
      if ($id === 0) {
        $form_state->setErrorByName("custom_dimensions][$index][id", $this->t('Enter the dimension ID.'));
      }
      elseif ($key === '') {
        $form_state->setErrorByName("custom_dimensions][$index][key", $this->t('Select the value of dimension @id.', ['@id' => $id]));
      }
      elseif (isset($dimensions[$id])) {
        $form_state->setErrorByName("custom_dimensions][$index][id", $this->t('Dimension @id is already used.', ['@id' => $id]));
      }
      else {
        $dimensions[$id] = $key;
      }
    }
    return $dimensions;
  }

}
