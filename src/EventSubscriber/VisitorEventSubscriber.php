<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\EventSubscriber;

use Drupal\Component\Serialization\Json;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\matomo_site_kit\VisitorEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tracks the events of the request.
 *
 * Without server-side tracking, the next page has to do it, because most of
 * these requests end with a redirect. That page may come from a cache and a
 * logout destroys the session, so a cookie carries the events. The script of
 * the next page deletes it.
 */
class VisitorEventSubscriber implements EventSubscriberInterface {

  public const COOKIE = 'matomo_site_kit_events';

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\matomo_site_kit\TrackingSettings $settings
   *   The settings.
   * @param \Drupal\matomo_site_kit\VisitorEvents $events
   *   The events.
   * @param \Closure $tracker
   *   Returns the server tracker, which few requests need.
   */
  public function __construct(
    protected TrackingSettings $settings,
    protected VisitorEvents $events,
    protected \Closure $tracker,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After core has replaced the redirects by safe ones.
    return [KernelEvents::RESPONSE => ['onRespond', -100]];
  }

  /**
   * Sends the events, or adds the cookie.
   */
  public function onRespond(ResponseEvent $event): void {
    $request = $event->getRequest();
    $events = $request->attributes->get(VisitorEvents::ATTRIBUTE);
    if (!$events || !$event->isMainRequest()) {
      return;
    }

    if ($this->settings->usesServer()) {
      $definitions = array_intersect_key($this->events->definitions(), $events);
      // Nobody waits for Matomo.
      drupal_register_shutdown_function(function () use ($request, $definitions): void {
        foreach ($definitions as $name => $definition) {
          ($this->tracker)()->trackEvent($request, $definition['category'], $definition['action'], $name);
        }
      });
      return;
    }

    $value = Json::encode(array_values($events));
    $event->getResponse()->headers->setCookie(
      Cookie::create(self::COOKIE, $value, time() + 60, $request->getBasePath() . '/', NULL, $request->isSecure(), FALSE)
    );
  }

}
