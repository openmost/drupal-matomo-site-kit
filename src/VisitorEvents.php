<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Collects what visitors have just done, as the server sees it.
 *
 * Other modules declare their events in hook_matomo_site_kit_events_alter() and
 * call add() when they happen.
 */
class VisitorEvents {

  /**
   * Request attribute that holds the events, for the response.
   *
   * @see \Drupal\matomo_site_kit\EventSubscriber\VisitorEventSubscriber
   */
  public const ATTRIBUTE = '_matomo_site_kit_events';

  public function __construct(
    protected TrackingSettings $settings,
    protected TrackingPolicy $policy,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * The events to track.
   *
   * @return array<string, array{category: string, action: string}>
   *   Category and action of the Matomo event, keyed by event name.
   */
  public function definitions(): array {
    $events = [];
    if ($this->settings->get('account_events')) {
      $events += [
        'login' => ['category' => 'Auth', 'action' => 'Login'],
        'logout' => ['category' => 'Auth', 'action' => 'Logout'],
        'sign_up' => ['category' => 'Auth', 'action' => 'Sign up'],
      ];
    }
    if ($this->settings->get('form_events')) {
      $events += [
        'webform_submit' => ['category' => 'Forms', 'action' => 'Webform submit'],
        'contact_form_submit' => ['category' => 'Forms', 'action' => 'Contact form submit'],
      ];
    }
    $this->moduleHandler->alter('matomo_site_kit_events', $events);
    return $events;
  }

  /**
   * Adds an event to the current request.
   *
   * @param string $name
   *   Name of a declared event, others are ignored.
   * @param string[] $values
   *   Values for the dataLayer, keyed by name. Never add personal data.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The visitor, the current user by default.
   */
  public function add(string $name, array $values = [], ?AccountInterface $account = NULL): void {
    $attributes = $this->requestStack->getMainRequest()?->attributes;
    if (!$attributes || !$this->settings->isActive() || !isset($this->definitions()[$name])) {
      return;
    }
    if (!$this->policy->isUserTrackable($account ?? $this->currentUser, $this->settings->get('excluded_roles') ?? [])) {
      return;
    }

    $events = $attributes->get(self::ATTRIBUTE, []);
    // A cookie carries the values, its size is limited.
    $events[$name] = ['event' => $name] + array_map(static fn (string $value): string => Unicode::truncate($value, 100), $values);
    // Some sites log users in as soon as they register, that is one event.
    if (isset($events['sign_up'])) {
      unset($events['login']);
    }
    $attributes->set(self::ATTRIBUTE, $events);
  }

}
