<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sends tracking requests from the server.
 */
class ServerTracker {

  /**
   * User agent substrings, the list of BotDetector in Matomo.
   *
   * Matomo discards the requests of any other agent.
   */
  protected const CHATBOTS = [
    'ChatGPT-User',
    'MistralAI-User',
    'Gemini-Deep-Research',
    'Claude-User',
    'Perplexity-User',
    'Google-GeminiNotebook',
    'Google-NotebookLM',
  ];

  /**
   * Cookie of the Matomo opt-out form.
   */
  protected const OPT_OUT_COOKIE = 'mtm_consent_removed';

  /**
   * Cache entry that exists for a while after a failure.
   *
   * Its value tells whether Matomo is out of order. Each attempt would keep a
   * PHP process busy, so the site would slow down with its Matomo.
   */
  protected const FAILURE_CID = 'matomo_site_kit:tracker_failure';
  protected const FAILURE_LIFETIME = 60;

  public function __construct(
    protected ClientInterface $httpClient,
    protected TrackingSettings $settings,
    protected MatomoConnection $connection,
    protected LoggerInterface $logger,
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
  ) {}

  /**
   * Whether a user agent belongs to a known AI chatbot.
   */
  public static function isChatbot(string $user_agent): bool {
    foreach (self::CHATBOTS as $needle) {
      if (stripos($user_agent, $needle) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a person asked for the page and did not object to the tracking.
   *
   * Matomo knows many more bots, this only spares requests for the obvious
   * ones. Cubot is a brand of phones.
   */
  public static function isVisitor(Request $request): bool {
    $user_agent = (string) $request->headers->get('User-Agent');
    $purpose = $request->headers->get('Sec-Purpose') . $request->headers->get('Purpose') . $request->headers->get('X-Moz');

    return $user_agent !== ''
      && !preg_match('/(?<!cu)bot|crawl|spider|slurp|curl|wget|python|java\/|monitor|googleagent|google-extended|devin\/|novaact/i', $user_agent)
      && stripos($purpose, 'prefetch') === FALSE
      && !$request->cookies->has(self::OPT_OUT_COOKIE);
  }

  /**
   * Records a page view or a site search.
   *
   * No visitor ID is sent, so Matomo recognizes the visitor of the day from the
   * IP address and the browser, without any cookie.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request of the visitor.
   * @param string $title
   *   Title of the page.
   * @param int $status
   *   HTTP status of the page.
   * @param array $parameters
   *   Tracking API parameters that depend on the page.
   */
  public function trackVisit(Request $request, string $title, int $status, array $parameters): void {
    if (!$this->settings->usesServer() || !$this->accepts($request)) {
      return;
    }

    $error = in_array($status, [403, 404], TRUE) && $this->settings->get('error_pages');
    if ($error) {
      // The title Matomo recommends, to list the errors and their links.
      $title = $status . '/URL = ' . rawurlencode($request->getRequestUri()) . '/From = ' . rawurlencode((string) $request->headers->get('Referer'));
    }
    $this->send($request, $parameters + ['action_name' => $title] + $this->visitor($request));
    if ($error) {
      $this->send($request, $this->event('Error', "Error $status", "error_$status") + array_intersect_key($parameters, ['uid' => TRUE]) + $this->visitor($request));
    }
  }

  /**
   * Records something that the visitor has just done.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request of the visitor.
   * @param string $category
   *   Category of the event.
   * @param string $action
   *   Action of the event.
   * @param string $name
   *   Name of the event.
   */
  public function trackEvent(Request $request, string $category, string $action, string $name): void {
    if ($this->settings->usesServer()) {
      $this->trackAction($request, $this->event($category, $action, $name));
    }
  }

  /**
   * Records something that the visitor has just done, other than an event.
   *
   * This also works next to the tracking of the browser. The request then joins
   * the visit of its cookie.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request of the visitor.
   * @param array $parameters
   *   Parameters of the Matomo tracking API.
   */
  public function trackAction(Request $request, array $parameters): void {
    if (!self::isVisitor($request) || !$this->accepts($request)) {
      return;
    }
    // One-time links hold a credential, and accounts have their own address.
    $path = preg_replace('#/user/(?:reset/|\d).*$#', '/user', $request->getPathInfo());
    $this->send($request, [
      'url' => $request->getSchemeAndHttpHost() . $request->getBasePath() . $path,
      'urlref' => '',
    ] + $parameters + $this->visitor($request) + array_filter([
      'cid' => $this->settings->usesServer() ? '' : $this->visitorId($request),
      'consent' => $this->hasMeasurementConsent($request) ? 1 : 0,
    ]));
  }

  /**
   * Whether the visitor has consented to the data that hybrid tracking holds.
   *
   * The tracker of the browser keeps this cookie while consent lasts.
   */
  protected function hasMeasurementConsent(Request $request): bool {
    return !$this->settings->usesTagManager() && !$this->settings->usesServer()
      && $this->settings->get('consent_mode') === 'hybrid'
      && $request->cookies->has('mtm_measurement_consent');
  }

  /**
   * The visitor ID that the tracker of the browser has stored, if any.
   *
   * It is only there when the visitor has accepted the cookies.
   */
  public function visitorId(Request $request): string {
    foreach ($request->cookies->all() as $name => $value) {
      // PHP replaces the dots of "_pk_id.1.1fff".
      if (is_string($value) && str_starts_with((string) $name, '_pk_id_' . $this->settings->siteId() . '_') && preg_match('/^([0-9a-f]{16})(?:\.|$)/', $value, $matches)) {
        return $matches[1];
      }
    }
    return '';
  }

  /**
   * Whether the visits can be sent and the browser does not object.
   */
  protected function accepts(Request $request): bool {
    // Matomo refuses the IP address of the visitor without a token, all visits
    // would come from this server.
    if (!$this->settings->isActive() || $this->settings->siteId() < 1 || !$this->connection->hasToken()) {
      return FALSE;
    }
    return !$this->settings->get('do_not_track')
      || ($request->headers->get('DNT') !== '1' && $request->headers->get('Sec-GPC') !== '1');
  }

  /**
   * Parameters that describe the visitor.
   */
  protected function visitor(Request $request): array {
    return [
      'urlref' => (string) $request->headers->get('Referer'),
      'lang' => (string) $request->headers->get('Accept-Language'),
      'cip' => (string) $request->getClientIp(),
      'token_auth' => $this->connection->token(),
    ];
  }

  /**
   * Parameters of an event.
   */
  protected function event(string $category, string $action, string $name): array {
    return ['ca' => 1, 'e_c' => $category, 'e_a' => $action, 'e_n' => $name];
  }

  /**
   * Records a page read by an AI chatbot, for Matomo 5.7 and later.
   *
   * Chatbots do not run JavaScript, so no tracking code can see them. Matomo
   * stores these requests in the AI chatbot reports and creates no visit.
   */
  public function trackChatbot(Request $request, string $title, int $status, int $server_time): void {
    if (!$this->settings->isActive() || !$this->settings->get('ai_chatbots') || $this->settings->siteId() < 1) {
      return;
    }

    $this->send($request, [
      'recMode' => 1,
      'source' => 'Drupal',
      'action_name' => $title,
      'http_status' => $status,
      'pf_srv' => $server_time,
    ]);
  }

  /**
   * Sends one request to Matomo.
   *
   * A failure is logged once a minute. If Matomo is out of order, nothing is
   * sent during that minute.
   */
  protected function send(Request $request, array $parameters): void {
    $failure = $this->cache->get(self::FAILURE_CID);
    if ($failure && $failure->data) {
      return;
    }

    try {
      $this->httpClient->request('POST', $this->settings->trackerUrl(), [
        'timeout' => 3,
        'connect_timeout' => 1,
        'allow_redirects' => FALSE,
        'headers' => ['User-Agent' => (string) $request->headers->get('User-Agent')],
        'form_params' => $parameters + [
          'idsite' => $this->settings->siteId(),
          'rec' => 1,
          'apiv' => 1,
          'send_image' => 0,
          'url' => $request->getUri(),
        ],
      ]);
    }
    catch (GuzzleException | \InvalidArgumentException $e) {
      if (!$failure) {
        $this->logger->warning('A request could not be sent to the Matomo tracker: @message', ['@message' => $e->getMessage()]);
      }
      $is_refusal = $e instanceof ClientException;
      $this->cache->set(self::FAILURE_CID, !$is_refusal, $this->time->getCurrentTime() + self::FAILURE_LIFETIME, ['config:matomo_site_kit.settings']);
    }
  }

}
