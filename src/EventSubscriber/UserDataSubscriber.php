<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\EventSubscriber;

use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Render\Markup;
use Drupal\matomo_site_kit\PageData;
use Drupal\matomo_site_kit\SnippetBuilder;
use Drupal\matomo_site_kit\TrackingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds the data of the user to the tracking code.
 *
 * In the page itself, it would keep the pages of logged in users out of the
 * dynamic page cache.
 */
class UserDataSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected TrackingSettings $settings,
    protected PageData $pageData,
    protected SnippetBuilder $snippetBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After the dynamic page cache, before the attachments are rendered.
    return [KernelEvents::RESPONSE => ['onRespond', 1]];
  }

  /**
   * Replaces the marker.
   */
  public function onRespond(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$response instanceof HtmlResponse) {
      return;
    }

    $attachments = $response->getAttachments();
    foreach ($attachments['html_head'] ?? [] as $index => [$element, $key]) {
      if ($key === 'matomo_site_kit') {
        $data_layer = $this->settings->usesTagManager() ? $this->settings->dataLayerName() : NULL;
        $user = $this->snippetBuilder->user($data_layer, $this->pageData->userId(), $data_layer === NULL ? [] : $this->pageData->userData());
        $attachments['html_head'][$index][0]['#value'] = Markup::create(str_replace(SnippetBuilder::USER_MARKER, $user, (string) $element['#value']));
        $response->setAttachments($attachments);
        return;
      }
    }
  }

}
