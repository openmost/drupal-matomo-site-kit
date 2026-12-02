<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\TrackingSettings;

/**
 * Entry of the module in the status report.
 */
class RequirementsHooks {

  use StringTranslationTrait;

  protected const OK = 0;
  protected const WARNING = 1;
  protected const ERROR = 2;

  public function __construct(
    protected TrackingSettings $settings,
    protected ModuleHandlerInterface $moduleHandler,
    protected MatomoConnection $connection,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $url = Url::fromRoute('matomo_site_kit.settings')->toString();

    if ($this->settings->isDisabled()) {
      $value = $this->t('Tracking is off');
      $description = $this->t('Nothing is sent to Matomo until you <a href=":url">choose a tracking method</a>.', [':url' => $url]);
      $severity = self::WARNING;
    }
    elseif (!$this->settings->isConfigured()) {
      $value = $this->t('Not configured');
      $description = $this->t('<a href=":url">Connect your Matomo instance</a> to start tracking.', [':url' => $url]);
      $severity = self::WARNING;
    }
    elseif ($this->moduleHandler->moduleExists('matomo')) {
      $value = $this->t('Visits may be counted twice');
      $description = $this->t('The Matomo Analytics module also adds a tracking code. Uninstall it.');
      $severity = self::ERROR;
    }
    elseif ($this->settings->usesServer() && !$this->connection->hasToken()) {
      $value = $this->t('Auth token missing');
      $description = $this->t('No visit is sent to Matomo until you <a href=":url">enter the auth token</a>.', [':url' => $url]);
      $severity = self::ERROR;
    }
    else {
      $value = match (TRUE) {
        $this->settings->usesTagManager() => $this->t('Tag Manager container @container', ['@container' => $this->settings->containerId()]),
        $this->settings->usesServer() => $this->t('Server-side tracking, site @site', ['@site' => $this->settings->siteId()]),
        default => $this->t('Classic tracking code, site @site', ['@site' => $this->settings->siteId()]),
      };
      $description = '';
      $severity = self::OK;
    }

    return [
      'matomo_site_kit' => [
        'title' => $this->t('Matomo Site Kit'),
        'value' => $value,
        'description' => $description,
        // The enum came with this hook, older versions expect the number.
        'severity' => enum_exists(RequirementSeverity::class) ? RequirementSeverity::from($severity) : $severity,
      ],
    ];
  }

}
