<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\EventSubscriber;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\matomo_site_kit\PageData;
use Drupal\matomo_site_kit\StackMiddleware\ServerTrackingMiddleware;
use Drupal\matomo_site_kit\TrackingPolicy;
use Drupal\matomo_site_kit\TrackingSettings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Describes trackable pages in a header that the page cache stores with them.
 *
 * The middleware that tracks from the server runs before the page cache, where
 * neither the route nor the content is known. It removes the header, which
 * never leaves the server.
 */
class PageDescriptionSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected TrackingSettings $settings,
    protected TrackingPolicy $policy,
    protected PageData $pageData,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After the dynamic page cache, before the attachments are rendered.
    return [KernelEvents::RESPONSE => ['onRespond', 1]];
  }

  /**
   * Adds the header.
   */
  public function onRespond(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!$event->isMainRequest() || !$response instanceof HtmlResponse || !$this->settings->isActive()) {
      return;
    }
    if (!$this->policy->isPageTrackable($this->settings->get('excluded_paths') ?? [])) {
      return;
    }

    $description = ['title' => $this->title((string) $response->getContent())];
    if ($this->settings->usesServer() && $this->policy->isUserTrackable($this->currentUser, $this->settings->get('excluded_roles') ?? [])) {
      $description['visit'] = $this->describeVisit($response);
    }
    $response->headers->set(ServerTrackingMiddleware::HEADER, base64_encode(Json::encode($description)));
  }

  /**
   * Parameters of the tracking request that depend on the page.
   */
  protected function describeVisit(HtmlResponse $response): array {
    $cacheability = new CacheableMetadata();
    $status = $response->getStatusCode();
    $data = $this->pageData->collect($status >= 400 ? $status : NULL, $cacheability);

    $parameters = ['uid' => $this->pageData->userId()];
    foreach ($this->pageData->customDimensions($data['context']) as $id => $value) {
      $parameters['dimension' . $id] = $value;
    }
    if ($view = $status >= 400 ? [] : $this->pageData->ecommerceView($cacheability)) {
      $parameters += [
        '_pks' => $view['sku'] ?? NULL,
        '_pkn' => $view['name'] ?? NULL,
        '_pkc' => empty($view['categories']) ? NULL : Json::encode($view['categories']),
        '_pkp' => $view['price'] ?? NULL,
      ];
    }
    if ($data['search'] !== NULL) {
      $parameters['search'] = $data['search'];
      $parameters['search_cat'] = $this->pageData->searchCategory();
      $parameters['search_count'] = $response->getAttachments()['drupalSettings']['matomoSiteKit']['searchCount'] ?? NULL;
    }
    $response->addCacheableDependency($cacheability);
    return array_filter($parameters, static fn (mixed $value): bool => $value !== NULL);
  }

  /**
   * Reads the title of the page.
   */
  protected function title(string $html): string {
    return preg_match('#<title[^>]*>(.*?)</title>#is', $html, $matches) ? trim(Html::decodeEntities($matches[1])) : '';
  }

}
