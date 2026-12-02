<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\EventSubscriber;

use Drupal\Core\Render\AttachmentsInterface;
use Drupal\csp\Csp;
use Drupal\csp\Event\PolicyAlterEvent;
use Drupal\csp\PolicyHelper;
use Drupal\matomo_site_kit\TrackingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Allows the tracking code in the policy of the Content Security Policy module.
 */
class CspSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected TrackingSettings $settings,
    protected ?PolicyHelper $policyHelper = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // The constant belongs to a module that may be missing.
    return ['csp.policy_alter' => 'onPolicyAlter'];
  }

  /**
   * Adds the hash of the inline script and the addresses of Matomo.
   */
  public function onPolicyAlter(PolicyAlterEvent $event): void {
    $response = $event->getResponse();
    if (!$response instanceof AttachmentsInterface) {
      return;
    }

    $policy = $event->getPolicy();
    $attachments = $response->getAttachments();
    if (isset($attachments['drupalSettings']['matomoSiteKit']['optOut'])) {
      $policy->fallbackAwareAppendIfEnabled('script-src', [$this->origin($this->settings->host())]);
      $policy->fallbackAwareAppendIfEnabled('script-src-elem', [$this->origin($this->settings->host())]);
    }

    foreach ($attachments['html_head'] ?? [] as [$element, $key]) {
      if ($key !== 'matomo_site_kit') {
        continue;
      }
      $tracker = $this->origin($this->settings->trackerUrl());
      $policy->fallbackAwareAppendIfEnabled('script-src', [$this->origin($this->settings->scriptUrl()), $tracker]);
      $policy->fallbackAwareAppendIfEnabled('script-src-elem', [$this->origin($this->settings->scriptUrl()), $tracker]);
      $policy->fallbackAwareAppendIfEnabled('connect-src', [$tracker]);
      $policy->fallbackAwareAppendIfEnabled('img-src', [$tracker]);

      if ($this->policyHelper) {
        $this->policyHelper->appendHash($policy, 'script', 'elem', [Csp::POLICY_UNSAFE_INLINE], Csp::calculateHash((string) $element['#value']));
      }
      else {
        $policy->fallbackAwareAppendIfEnabled('script-src', [Csp::POLICY_UNSAFE_INLINE]);
      }
      return;
    }
  }

  /**
   * Protocol and domain of a URL.
   */
  protected function origin(string $url): string {
    return (string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $url);
  }

}
