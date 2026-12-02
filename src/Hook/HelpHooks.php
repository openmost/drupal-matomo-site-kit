<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Help page and templates of the module.
 */
class HelpHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name): string {
    if ($route_name !== 'help.page.matomo_site_kit') {
      return '';
    }

    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Matomo Site Kit connects this site to Matomo Analytics. It loads your Tag Manager container or the classic tracking code, or tracks visits from the server. It describes each page, and records site searches and AI chatbots.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2><dl>';
    $output .= '<dt>' . $this->t('Connecting Matomo') . '</dt>';
    $output .= '<dd>' . $this->t('Enter the URL of your instance, choose a tracking method and enter its container or site ID on the <a href=":settings">settings page</a>.', [':settings' => Url::fromRoute('matomo_site_kit.settings')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Using the dataLayer') . '</dt>';
    $output .= '<dd>' . $this->t('In Matomo Tag Manager, create a Data-Layer variable named after a key, such as page_type, then use it in your tags and triggers.') . '</dd>';
    $output .= '<dt>' . $this->t('Reading reports') . '</dt>';
    $output .= '<dd>' . $this->t('With an auth token, figures appear in <a href=":report">Reports</a> and in the Statistics tab of each content.', [':report' => Url::fromRoute('matomo_site_kit.report')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Placing blocks') . '</dt>';
    $output .= '<dd>' . $this->t('The "Matomo opt-out" block goes on your privacy page. The "Matomo key figures" block goes on a dashboard, only users who may view Matomo reports see it.') . '</dd>';
    return $output . '</dl>';
  }

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'matomo_site_kit_kpis' => [
        'variables' => ['items' => []],
      ],
      'matomo_site_kit_chart' => [
        'variables' => [
          'type' => 'lines',
          'title' => NULL,
          'series' => [],
          'days' => [],
          'ticks' => [],
        ],
      ],
      'matomo_site_kit_donut' => [
        'variables' => [
          'title' => NULL,
          'total' => NULL,
          'total_label' => NULL,
          'slices' => [],
        ],
      ],
    ];
  }

}
