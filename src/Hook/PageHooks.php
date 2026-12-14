<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;
use Drupal\Core\Session\AccountInterface;
use Drupal\matomo_site_kit\ConsentServices;
use Drupal\matomo_site_kit\PageData;
use Drupal\matomo_site_kit\SearchDetector;
use Drupal\matomo_site_kit\SnippetBuilder;
use Drupal\matomo_site_kit\TrackingPolicy;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\matomo_site_kit\VisitorEvents;
use Drupal\views\ViewExecutable;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Adds the tracking code to pages.
 */
class PageHooks {

  public function __construct(
    protected TrackingSettings $settings,
    protected TrackingPolicy $policy,
    protected PageData $pageData,
    protected SearchDetector $searchDetector,
    protected SnippetBuilder $snippetBuilder,
    protected VisitorEvents $visitorEvents,
    protected ConsentServices $consentServices,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
  ) {}

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $cacheability = CacheableMetadata::createFromRenderArray($attachments)
      ->addCacheableDependency($this->settings->config());

    if ($this->settings->isActive()) {
      $cacheability->addCacheContexts([
        'route',
        'url.path',
        // Their values are credentials or personal data.
        'url.query_args:name',
        'url.query_args:pass-reset-token',
        'user.roles',
        ...$this->searchDetector->getCacheContexts(),
      ]);
      if ($this->policy->isPageTrackable($this->settings->get('excluded_paths') ?? [])) {
        $this->attach($attachments, $cacheability);
      }
    }

    $cacheability->applyTo($attachments);
  }

  /**
   * Implements hook_views_pre_build().
   *
   * Some pagers do not count the results, and Matomo needs their number.
   */
  #[Hook('views_pre_build')]
  public function viewsPreBuild(ViewExecutable $view): void {
    if ($this->settings->isActive() && $this->settings->get('site_search') && $this->searchDetector->isPageView($view) && $this->searchDetector->getKeyword() !== '') {
      $view->get_total_rows = TRUE;
    }
  }

  /**
   * Implements hook_views_post_render().
   */
  #[Hook('views_post_render')]
  public function viewsPostRender(ViewExecutable $view, mixed &$output): void {
    if (!is_array($output) || !$this->searchDetector->isPageView($view) || $this->searchDetector->getKeyword() === '') {
      return;
    }
    CacheableMetadata::createFromRenderArray($output)
      ->addCacheableDependency($this->settings->config())
      ->applyTo($output);
    if (!$this->settings->isActive() || !$this->settings->get('site_search')) {
      return;
    }
    $output['#attached']['drupalSettings']['matomoSiteKit']['searchCount'] = max((int) $view->total_rows, count($view->result));
  }

  /**
   * Attaches the snippet and the search data.
   */
  protected function attach(array &$attachments, CacheableMetadata $cacheability): void {
    $user_tracked = $this->policy->isUserTrackable($this->currentUser, $this->settings->get('excluded_roles') ?? []);
    $tag_manager = $this->settings->usesTagManager();
    // The count serves the script below and the tracking from the server.
    $count = $this->searchDetector->getCoreSearchCount();
    if ($count !== NULL && $this->settings->get('site_search')) {
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['searchCount'] = $count;
    }
    if ($this->settings->usesServer()) {
      return;
    }
    // Excluded users keep the dataLayer, custom code may rely on it.
    if (!$user_tracked && !$tag_manager) {
      return;
    }

    $error_status = $this->errorStatus();
    $data = $this->pageData->collect($error_status, $cacheability);
    $data_layer = $this->settings->dataLayerName();
    $error = in_array($error_status, [403, 404], TRUE) && $this->settings->get('error_pages') ? $error_status : NULL;

    if ($tag_manager) {
      $js = $this->snippetBuilder->tagManager($this->dataLayerPushes($data['context']), $data_layer, $user_tracked ? $this->settings->scriptUrl() : NULL, $error ? "error_$error" : NULL);
    }
    else {
      $js = $this->snippetBuilder->classic($this->settings->scriptUrl(), $this->settings->trackerUrl(), $this->settings->siteId(), [
        'consent_mode' => $this->settings->get('consent_mode'),
        'do_not_track' => $this->settings->get('do_not_track'),
        'domains' => $this->settings->get('domains'),
        'heartbeat' => $this->settings->get('heartbeat'),
        'dimensions' => $this->pageData->customDimensions($data['context']),
        'ecommerce_view' => $error_status ? [] : $this->pageData->ecommerceView($cacheability),
        'custom_code' => $this->settings->get('custom_code'),
        'page_view' => $data['search'] === NULL,
        'error' => $error,
      ]);
    }

    if ($user_tracked) {
      $this->attachResourceHints($attachments);
    }
    $attachments['#attached']['html_head'][] = [
      [
        '#type' => 'html_tag',
        '#tag' => 'script',
        '#value' => Markup::create($js),
      ],
      'matomo_site_kit',
    ];

    if ($tag_manager && $this->settings->get('datalayer.forms')) {
      $attachments['#attached']['library'][] = 'matomo_site_kit/forms';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['forms'] = $data_layer;
    }

    $queue = $tag_manager ? $data_layer : '_paq';
    if ($this->settings->get('contact_links')) {
      $attachments['#attached']['library'][] = 'matomo_site_kit/contact';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['contact'] = $queue;
    }
    if ($definitions = $this->visitorEvents->definitions()) {
      $attachments['#attached']['library'][] = 'matomo_site_kit/events';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['events'] = [
        'queue' => $queue,
        'definitions' => $definitions,
        'cookiePath' => $this->requestStack->getCurrentRequest()->getBasePath() . '/',
      ];
    }
    if ($consent = $this->consent($queue, $cacheability)) {
      $attachments['#attached']['library'][] = 'matomo_site_kit/consent';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['consent'] = $consent;
    }
    if ($message_types = $this->settings->get('message_types')) {
      $attachments['#attached']['library'][] = 'matomo_site_kit/messages';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['messages'] = [
        'queue' => $queue,
        'types' => $message_types,
      ];
    }

    if ($data['search'] !== NULL) {
      $attachments['#attached']['library'][] = 'matomo_site_kit/search';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['search'] = [
        'queue' => $tag_manager && $this->settings->get('site_search_target') === 'datalayer' ? $data_layer : '_paq',
        // The tracker of a container exists once its first tag has fired.
        'wait' => $tag_manager,
        'keyword' => $data['search'],
        'category' => $this->searchDetector->getCategory(),
      ];
    }
  }

  /**
   * What to push when the choice made in the cookie banner is known.
   *
   * @return array|null
   *   The settings of the script, NULL when no banner is followed.
   */
  protected function consent(string $queue, CacheableMetadata $cacheability): ?array {
    $choice = $this->consentServices->resolve((string) $this->settings->get('consent_service'), $cacheability);
    [$module, $service] = explode(':', $choice, 2) + ['', ''];
    if ($module === '') {
      return NULL;
    }
    $consent = ['provider' => $module, 'service' => $service, 'queue' => $queue];
    if ($queue !== '_paq') {
      return $consent + [
        'granted' => ['event' => 'cmp_consent_granted'],
        'denied' => ['event' => 'cmp_consent_denied'],
      ];
    }
    return match ($this->settings->get('consent_mode')) {
      'require_consent' => $consent + [
        'granted' => ['rememberConsentGiven'],
        'denied' => ['forgetConsentGiven'],
      ],
      'require_cookie_consent' => $consent + [
        'granted' => ['rememberCookieConsentGiven'],
        'denied' => ['forgetCookieConsentGiven'],
      ],
      'hybrid' => $consent + [
        'granted' => ['rememberConsentGiven'],
        'denied' => ['forgetConsentGiven'],
        'hybrid' => TRUE,
      ],
      default => NULL,
    };
  }

  /**
   * Lets browsers connect to Matomo and fetch its script early.
   *
   * Matomo Cloud serves the script from a CDN and receives the visits on the
   * domain of the instance, On-Premise does both on one domain.
   */
  protected function attachResourceHints(array &$attachments): void {
    $origin = static fn (string $url): string => (string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $url);
    $script_url = $this->settings->scriptUrl();
    $hints = [
      'preconnect' => ['href' => $origin($script_url)],
      'dns-prefetch' => ['href' => $origin($this->settings->trackerUrl())],
      'preload' => ['href' => $script_url, 'as' => 'script'],
    ];
    if ($hints['preconnect'] === $hints['dns-prefetch']) {
      unset($hints['dns-prefetch']);
    }
    foreach ($hints as $rel => $hint) {
      $attachments['#attached']['html_head'][] = [
        [
          '#type' => 'html_tag',
          '#tag' => 'link',
          '#attributes' => ['rel' => $rel] + $hint,
        ],
        'matomo_site_kit_' . $rel,
      ];
    }
  }

  /**
   * Objects pushed to the dataLayer before the container starts.
   *
   * @return array[]
   *   The objects.
   */
  protected function dataLayerPushes(array $context): array {
    $pushes = [];
    if ($this->settings->get('datalayer.config')) {
      $pushes[] = [
        'matomo' => array_filter([
          'host' => $this->settings->host(),
          'site_id' => $this->settings->siteId(),
          'container_id' => $this->settings->containerId(),
        ]),
        'drupal' => ['environment' => $this->settings->environment()],
      ];
    }
    if ($this->settings->get('datalayer.page_context')) {
      $pushes[] = $context;
    }
    return $pushes;
  }

  /**
   * HTTP status when the page replaces another one after an error.
   */
  protected function errorStatus(): ?int {
    $exception = $this->requestStack->getCurrentRequest()->attributes->get('exception');
    return $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : NULL;
  }

}
