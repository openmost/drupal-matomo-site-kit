<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Takes over the settings of the Matomo Analytics module (drupal/matomo).
 */
class LegacyModuleImporter {

  public function __construct(protected ConfigFactoryInterface $configFactory) {}

  /**
   * Copies what both modules have in common.
   *
   * Tracking stays off, otherwise every visit would be counted twice until the
   * other module is uninstalled.
   *
   * @return bool
   *   Whether settings were found.
   */
  public function import(): bool {
    $legacy = $this->configFactory->get('matomo.settings');
    $host = $legacy->get('url_https') ?: $legacy->get('url_http');
    if (!$host) {
      return FALSE;
    }

    $settings = $this->configFactory->getEditable('matomo_site_kit.settings')
      ->set('host', TrackingSettings::normalizeHost($host))
      ->set('site_id', (int) $legacy->get('site_id'))
      ->set('user_id', (bool) $legacy->get('track.userid'))
      ->set('consent_mode', $legacy->get('privacy.disablecookies') ? 'disable_cookies' : 'none')
      ->set('do_not_track', (bool) $legacy->get('privacy.donottrack'))
      ->set('contact_links', (bool) $legacy->get('track.mailto'))
      ->set('site_search', (bool) $legacy->get('track.site_search'))
      ->set('message_types', array_values(array_filter($legacy->get('track.messages') ?? [])))
      ->set('method', TrackingSettings::METHOD_DISABLED);

    // In mode 0 the checked roles are the tracked ones, the opposite of ours.
    if ((int) $legacy->get('visibility.user_role_mode') === 1) {
      $settings->set('excluded_roles', array_values(array_filter($legacy->get('visibility.user_role_roles') ?? [])));
    }

    // In mode 1 the listed paths are the tracked ones. Administration pages are
    // never tracked here.
    if ((int) $legacy->get('visibility.request_path_mode') === 0) {
      $paths = preg_split('/\R/', (string) $legacy->get('visibility.request_path_pages'), -1, PREG_SPLIT_NO_EMPTY);
      $settings->set('excluded_paths', array_values(preg_grep('#^/(?!admin|batch|node/add)#', array_map('trim', $paths))));
    }

    foreach ($this->configFactory->listAll('matomo_tagmanager.') as $name) {
      $container = $this->configFactory->get($name);
      if ($container->get('status') && $container->get('container_url')) {
        $settings->set('container_id', TrackingSettings::normalizeContainerId($container->get('container_url')));
        break;
      }
    }

    $settings->save();
    return TRUE;
  }

}
