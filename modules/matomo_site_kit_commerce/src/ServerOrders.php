<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit_commerce;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\matomo_site_kit\ConsentServices;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\ServerTracker;
use Drupal\matomo_site_kit\TrackingSettings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tells whether Drupal sends the carts and orders next to the browser.
 *
 * They are then complete even if the browser blocks Matomo.
 */
class ServerOrders {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected TrackingSettings $settings,
    protected MatomoConnection $connection,
    protected ConsentServices $consentServices,
    protected \Closure $tracker,
  ) {}

  /**
   * Whether the option is on and can work.
   */
  public function isEnabled(): bool {
    return !$this->settings->usesServer()
      && $this->configFactory->get('matomo_site_kit_commerce.settings')->get('server')
      && $this->settings->siteId() > 0
      && $this->connection->hasToken();
  }

  /**
   * Whether the carts and orders of this visitor are sent.
   */
  public function accepts(Request $request): bool {
    if (!$this->isEnabled() || !ServerTracker::isVisitor($request)) {
      return FALSE;
    }
    // The server does not see the choice made in a cookie banner. The cookie of
    // the tracker is the proof that the visitor has accepted.
    return !$this->waitsForConsent() || ($this->tracker)()->visitorId($request) !== '';
  }

  /**
   * Whether the browser waits for the consent of the visitor.
   */
  protected function waitsForConsent(): bool {
    return $this->settings->usesTagManager()
      ? $this->consentServices->resolve((string) $this->settings->get('consent_service'), new CacheableMetadata()) !== ''
      : $this->settings->get('consent_mode') === 'require_consent';
  }

}
