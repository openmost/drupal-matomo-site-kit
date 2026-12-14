<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Serialization\Json;

/**
 * Builds the inline JavaScript of both tracking methods.
 *
 * Json::encode() escapes HTML characters, so values cannot close the script
 * element.
 */
class SnippetBuilder {

  /**
   * Comment replaced by the data of the user, once the page has been cached.
   *
   * @see \Drupal\matomo_site_kit\EventSubscriber\UserDataSubscriber
   */
  public const USER_MARKER = '/*matomo_site_kit_user*/';

  /**
   * Tag Manager: the dataLayer first, then the container.
   *
   * @param array[] $pushes
   *   Objects to push before the container starts.
   * @param string $name
   *   Name of the dataLayer, _mtm or dataLayer.
   * @param string|null $script_url
   *   URL of the container, NULL to only fill the dataLayer.
   * @param string|null $event
   *   Event to push once the container has started, if any.
   */
  public function tagManager(array $pushes, string $name, ?string $script_url, ?string $event = NULL): string {
    $js = "window.$name=window.$name||[];";
    foreach ($pushes as $push) {
      $js .= "window.$name.push(" . Json::encode($push) . ');';
    }
    $js .= self::USER_MARKER;
    if ($script_url !== NULL) {
      // The start event is always read from the queue of Matomo.
      $js .= "var _mtm=window._mtm=window._mtm||[];_mtm.push({'mtm.startTime':(new Date().getTime()),'event':'mtm.Start'});" . $this->loader($script_url);
    }
    if ($event !== NULL) {
      $js .= "window.$name.push(" . Json::encode(['event' => $event]) . ');';
    }
    return $js;
  }

  /**
   * Classic tracking code.
   *
   * @param string $script_url
   *   URL of matomo.js.
   * @param string $tracker_url
   *   URL of matomo.php.
   * @param int $site_id
   *   Matomo site ID.
   * @param array $options
   *   Values from the settings and the page:
   *   - consent_mode: none, require_consent, require_cookie_consent,
   *     disable_cookies or hybrid.
   *   - do_not_track: whether to respect the setting of the browser.
   *   - domains: domains of the same site.
   *   - heartbeat: delay in seconds, 0 to disable.
   *   - dimensions: values keyed by action custom dimension ID.
   *   - ecommerce_view: the product or the category of the page.
   *   - custom_code: JavaScript to run before the page view.
   *   - page_view: FALSE when trackSiteSearch replaces the page view.
   *   - error: 403 or 404, if the page is an error to track.
   */
  public function classic(string $script_url, string $tracker_url, int $site_id, array $options): string {
    $commands = match ($options['consent_mode'] ?? 'none') {
      'require_consent' => [['requireConsent']],
      'require_cookie_consent' => [['requireCookieConsent']],
      'disable_cookies' => [['disableCookies']],
      default => [],
    };
    // Matomo before 6.1 throws on a method it does not know, and the page
    // view would be lost.
    $hybrid = ($options['consent_mode'] ?? '') === 'hybrid' ? '_paq.push([function(){if(this.requireConsentForRestrictedData){this.requireConsentForRestrictedData();}}]);' : '';
    $commands[] = ['setTrackerUrl', $tracker_url];
    $commands[] = ['setSiteId', (string) $site_id];
    if (!empty($options['do_not_track'])) {
      $commands[] = ['setDoNotTrack', TRUE];
    }
    if (!empty($options['domains'])) {
      $commands[] = ['setDomains', $options['domains']];
      $commands[] = ['enableCrossDomainLinking'];
    }
    if (!empty($options['heartbeat'])) {
      $commands[] = ['enableHeartBeatTimer', (int) $options['heartbeat']];
    }
    foreach ($options['dimensions'] ?? [] as $id => $value) {
      $commands[] = ['setCustomDimension', (int) $id, (string) $value];
    }
    if ($view = $options['ecommerce_view'] ?? []) {
      $commands[] = [
        'setEcommerceView',
        $view['sku'] ?? FALSE,
        $view['name'] ?? FALSE,
        $view['categories'] ?? [],
        $view['price'] ?? FALSE,
      ];
    }
    $js = 'var _paq=window._paq=window._paq||[];' . $hybrid . $this->commands($commands) . self::USER_MARKER;

    $commands = ($options['page_view'] ?? TRUE) ? [['trackPageView']] : [];
    if ($error = $options['error'] ?? NULL) {
      // The title Matomo recommends, to list the errors and their links.
      $js .= "_paq.push(['setDocumentTitle','$error/URL = '+encodeURIComponent(location.pathname+location.search)+'/From = '+encodeURIComponent(document.referrer)]);";
      $commands[] = ['trackEvent', 'Error', "Error $error", "error_$error"];
    }
    $commands[] = ['enableLinkTracking'];
    if (!empty($options['custom_code'])) {
      $js .= "\n" . $options['custom_code'] . "\n";
    }
    return $js . $this->commands($commands) . $this->loader($script_url);
  }

  /**
   * Data of the user, for the place of the marker.
   *
   * @param string|null $name
   *   Name of the dataLayer, NULL for the classic tracking code.
   * @param string|null $user_id
   *   The User ID.
   * @param array $user_data
   *   The user-provided data, only used in the dataLayer.
   */
  public function user(?string $name, ?string $user_id, array $user_data): string {
    if ($name === NULL) {
      return $user_id === NULL ? '' : $this->commands([['setUserId', $user_id]]);
    }
    $push = array_filter(['user_id' => $user_id, 'user_data' => $user_data]);
    return $push ? "window.$name.push(" . Json::encode($push) . ');' : '';
  }

  /**
   * Writes commands of the Matomo tracker.
   */
  protected function commands(array $commands): string {
    return implode('', array_map(static fn (array $command): string => '_paq.push(' . Json::encode($command) . ');', $commands));
  }

  /**
   * Loads a script asynchronously without leaking variables.
   */
  protected function loader(string $url): string {
    return "(function(d){var g=d.createElement('script'),s=d.getElementsByTagName('script')[0];g.async=true;g.src=" . Json::encode($url) . ";s.parentNode.insertBefore(g,s);})(document);";
  }

}
