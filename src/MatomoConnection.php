<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Talks to the Matomo instance from the server.
 *
 * The token lives in the state, not in the configuration, because the
 * configuration is exported to files that end up in version control. It can
 * also be set in settings.php, in $settings['matomo_site_kit.token'].
 */
class MatomoConnection {

  protected const STATE_KEY = 'matomo_site_kit.token';
  protected const CACHE_LIFETIME = 600;

  /**
   * Pages do not wait for an instance that has just failed to answer.
   */
  protected const FAILURE_LIFETIME = 60;

  public function __construct(
    protected ClientInterface $httpClient,
    protected TrackingSettings $settings,
    protected StateInterface $state,
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * Whether the Reporting API can be called.
   */
  public function canReport(): bool {
    return $this->settings->host() !== '' && $this->settings->siteId() > 0 && $this->hasToken();
  }

  /**
   * Whether a token is known.
   */
  public function hasToken(): bool {
    return $this->token() !== '';
  }

  /**
   * Whether settings.php sets the token.
   */
  public function isTokenOverridden(): bool {
    return (bool) Settings::get(self::STATE_KEY);
  }

  /**
   * Saves the token.
   */
  public function setToken(#[\SensitiveParameter] string $token): void {
    $this->state->set(self::STATE_KEY, $token);
  }

  /**
   * Deletes the saved token.
   */
  public function deleteToken(): void {
    $this->state->delete(self::STATE_KEY);
  }

  /**
   * Downloads matomo.js or a container, NULL when it is not served.
   */
  public function fetchScript(string $url): ?string {
    try {
      $response = $this->httpClient->request('GET', $url, [
        'timeout' => 5,
        'connect_timeout' => 3,
        'allow_redirects' => FALSE,
      ]);
      return $response->getStatusCode() === 200 ? (string) $response->getBody() : NULL;
    }
    catch (GuzzleException | \InvalidArgumentException) {
      return NULL;
    }
  }

  /**
   * Reads several reports in one request, results are cached for ten minutes.
   *
   * A failure is remembered for one minute, under the same key.
   *
   * @param array $requests
   *   API method and parameters of each report, keyed by a name.
   *
   * @return array[]
   *   The reports Matomo could build, under the same names.
   */
  public function reports(array $requests): array {
    $urls = [];
    foreach (array_values($requests) as [$method, $parameters]) {
      $urls[] = http_build_query(['method' => $method, 'idSite' => $this->settings->siteId()] + $parameters);
    }
    $language = $this->languageManager->getCurrentLanguage()->getId();
    // Another token may have access to other sites.
    $cid = 'matomo_site_kit:' . hash('sha256', Json::encode([$this->settings->host(), $this->token(), $language, $urls]));
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    $answers = $this->call('API.getBulkRequest', ['urls' => $urls, 'language' => $language]);
    $reports = [];
    foreach (array_keys($requests) as $index => $name) {
      $answer = $answers[$index] ?? NULL;
      // A report may be refused alone, when its plugin is off for example.
      if (is_array($answer) && ($answer['result'] ?? NULL) !== 'error') {
        $reports[$name] = $answer;
      }
      elseif (is_array($answer)) {
        $this->logger->warning('@method was refused by Matomo: @message', [
          '@method' => $requests[$name][0],
          '@message' => $answer['message'] ?? '',
        ]);
      }
    }

    $lifetime = $reports ? self::CACHE_LIFETIME : self::FAILURE_LIFETIME;
    $this->cache->set($cid, $reports, $this->time->getRequestTime() + $lifetime, ['config:matomo_site_kit.settings']);
    return $reports;
  }

  /**
   * Calls a method of the Matomo API.
   *
   * @param string $method
   *   The API method, such as "VisitsSummary.get".
   * @param array $parameters
   *   Its parameters, the site ID is added.
   *
   * @return array|null
   *   The decoded answer, NULL when Matomo could not answer.
   */
  public function call(string $method, array $parameters): ?array {
    return $this->send($this->settings->host(), $this->token(), $method, $parameters + ['idSite' => $this->settings->siteId()]);
  }

  /**
   * Reads the name of a site, to test an address and a token.
   */
  public function siteName(string $host, #[\SensitiveParameter] string $token, int $site_id): ?string {
    $site = $this->send($host, $token, 'SitesManager.getSiteFromId', ['idSite' => $site_id]);
    return is_string($site['name'] ?? NULL) ? $site['name'] : NULL;
  }

  /**
   * Sends a request to the Matomo API.
   */
  protected function send(string $host, #[\SensitiveParameter] string $token, string $method, array $parameters): ?array {
    try {
      $response = $this->httpClient->request('POST', $host . '/index.php', [
        'timeout' => 15,
        'connect_timeout' => 3,
        // A redirect would send the token to another address.
        'allow_redirects' => FALSE,
        // Matomo refuses a token sent in the URL.
        'form_params' => [
          'module' => 'API',
          'format' => 'JSON',
          'method' => $method,
          'token_auth' => $token,
        ] + $parameters,
      ]);
      $data = Json::decode((string) $response->getBody());
    }
    catch (GuzzleException | \InvalidArgumentException $e) {
      $this->logger->warning('@method could not be called in Matomo: @message', [
        '@method' => $method,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }

    if (!is_array($data) || ($data['result'] ?? NULL) === 'error') {
      $this->logger->warning('@method was refused by Matomo: @message', [
        '@method' => $method,
        '@message' => is_array($data) ? (string) ($data['message'] ?? '') : 'the answer is not JSON',
      ]);
      return NULL;
    }
    return $data;
  }

  /**
   * The token, settings.php first.
   */
  public function token(): string {
    return (string) (Settings::get(self::STATE_KEY) ?: $this->state->get(self::STATE_KEY, ''));
  }

}
