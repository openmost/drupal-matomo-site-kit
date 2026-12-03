<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Site\Settings;

/**
 * Read access to the module settings and the URLs derived from them.
 */
class TrackingSettings {

  public const METHOD_TAG_MANAGER = 'tag_manager';
  public const METHOD_DISABLED = 'disabled';
  public const METHOD_CLASSIC = 'classic';
  public const METHOD_SERVER = 'server';

  /**
   * Variables of Acquia, Pantheon, Platform.sh and Lagoon.
   */
  protected const ENVIRONMENT_VARIABLES = [
    'AH_SITE_ENVIRONMENT',
    'PANTHEON_ENVIRONMENT',
    'PLATFORM_ENVIRONMENT_TYPE',
    'LAGOON_ENVIRONMENT_TYPE',
  ];

  public function __construct(protected ConfigFactoryInterface $configFactory) {}

  /**
   * The settings with their overrides, which settings.php may set per server.
   */
  public function config(): ImmutableConfig {
    return $this->configFactory->get('matomo_site_kit.settings');
  }

  /**
   * Reads one setting.
   */
  public function get(string $key): mixed {
    return $this->config()->get($key);
  }

  /**
   * Whether the instance, and its container or site, are known.
   */
  public function isConfigured(): bool {
    return $this->host() !== ''
      && ($this->usesTagManager() ? $this->containerId() !== '' : $this->siteId() > 0);
  }

  /**
   * Whether tracking is configured and switched on.
   */
  public function isActive(): bool {
    return !$this->isDisabled() && $this->isConfigured();
  }

  /**
   * Whether tracking is switched off, reports and annotations still work.
   */
  public function isDisabled(): bool {
    return $this->get('method') === self::METHOD_DISABLED;
  }

  /**
   * Whether the Tag Manager container is loaded.
   */
  public function usesTagManager(): bool {
    return $this->get('method') === self::METHOD_TAG_MANAGER;
  }

  /**
   * Whether Drupal sends the visits itself, without any script.
   */
  public function usesServer(): bool {
    return $this->get('method') === self::METHOD_SERVER;
  }

  /**
   * Base URL of the Matomo instance, without trailing slash.
   */
  public function host(): string {
    return rtrim((string) $this->get('host'), '/');
  }

  /**
   * The Matomo site ID, 0 when unknown.
   *
   * Optional with Tag Manager, only reports and AI chatbots need it then.
   */
  public function siteId(): int {
    return (int) $this->get('site_id');
  }

  /**
   * The Tag Manager container ID, empty when unknown.
   */
  public function containerId(): string {
    return (string) $this->get('container_id');
  }

  /**
   * Name of the global variable used as dataLayer.
   */
  public function dataLayerName(): string {
    return $this->get('datalayer.name') === 'dataLayer' ? 'dataLayer' : '_mtm';
  }

  /**
   * URL that receives the tracking requests.
   */
  public function trackerUrl(): string {
    return $this->host() . '/matomo.php';
  }

  /**
   * Name of the environment, such as production or staging.
   *
   * Drupal has no such notion. It comes from settings.php, else from what the
   * hosting platform announces, else it is production.
   *
   * @code
   * $settings['matomo_site_kit.environment'] = 'staging';
   * @endcode
   */
  public function environment(): string {
    if ($environment = Settings::get('matomo_site_kit.environment')) {
      return (string) $environment;
    }
    if (getenv('IS_DDEV_PROJECT') === 'true') {
      return 'local';
    }
    foreach (self::ENVIRONMENT_VARIABLES as $variable) {
      $environment = strtolower((string) getenv($variable));
      if ($environment !== '') {
        return match ($environment) {
          'prod', 'live' => 'production',
          'test', 'stage' => 'staging',
          'dev' => 'development',
          default => $environment,
        };
      }
    }
    return 'production';
  }

  /**
   * URL of matomo.js or of the Tag Manager container.
   */
  public function scriptUrl(): string {
    return self::buildScriptUrl($this->host(), $this->usesTagManager() ? $this->containerId() : NULL);
  }

  /**
   * Builds the script URL, Matomo Cloud serves its files from a CDN.
   */
  public static function buildScriptUrl(string $host, ?string $container_id): string {
    $cloud = preg_match('#^https://([a-z0-9-]+\.(?:matomo|innocraft)\.cloud)$#i', $host, $matches) === 1;
    $base = $cloud ? 'https://cdn.matomo.cloud/' . $matches[1] : $host;

    if ($container_id === NULL) {
      return $base . '/matomo.js';
    }
    return $base . ($cloud ? '/container_' : '/js/container_') . $container_id . '.js';
  }

  /**
   * Reduces anything users paste to the base URL of the Matomo instance.
   */
  public static function normalizeHost(string $value): string {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    if (!preg_match('#^https?://#i', $value)) {
      $value = 'https://' . ltrim($value, '/');
    }
    $value = preg_replace('/[?#].*$/', '', $value);
    // The CDN path starts with the instance, a custom domain on some accounts.
    $value = preg_replace('#^https?://cdn\.(?:matomo|innocraft)\.cloud/([a-z0-9-]+(?:\.[a-z0-9-]+)+)(?:/.*)?$#i', 'https://$1', $value);
    $value = preg_replace('#^http://([a-z0-9-]+\.(?:matomo|innocraft)\.cloud)(?=/|$)#i', 'https://$1', $value);
    $value = preg_replace('#/(index\.php|matomo\.php|matomo\.js|piwik\.php|piwik\.js|js/container_[^/]*)$#i', '', $value);
    return rtrim($value, '/');
  }

  /**
   * Extracts the container ID from an ID, a URL or the whole embed code.
   *
   * The ID of a non-live environment carries a suffix, such as
   * "abcd1234_staging_0123456789abcdef", and is kept whole.
   */
  public static function normalizeContainerId(string $value): string {
    $value = trim($value);
    if (preg_match('/container_([A-Za-z0-9_]+)\.js/', $value, $matches)) {
      return $matches[1];
    }
    return $value;
  }

  /**
   * Reads the site ID in the content of a container, 0 if none.
   */
  public static function extractSiteId(string $script): int {
    return preg_match('/addContainer\(\{"id":"[^"]*",[^{}]*?"idsite":"?(\d+)/', $script, $matches) ? (int) $matches[1] : 0;
  }

}
