<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\StackMiddleware;

use Drupal\Component\Serialization\Json;
use Drupal\matomo_site_kit\ServerTracker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tracks visits and AI chatbots from the server, cached pages included.
 */
class ServerTrackingMiddleware implements HttpKernelInterface {

  /**
   * Header that carries the description of the page up to this class.
   *
   * @see \Drupal\matomo_site_kit\EventSubscriber\PageDescriptionSubscriber
   */
  public const HEADER = 'X-Matomo-Site-Kit';

  /**
   * Constructs the middleware.
   *
   * @param \Symfony\Component\HttpKernel\HttpKernelInterface $httpKernel
   *   The decorated kernel.
   * @param \Closure $tracker
   *   Returns the server tracker. The closure keeps it out of the requests
   *   that have nothing to track.
   * @param \Closure $settings
   *   Returns the settings.
   */
  public function __construct(
    protected HttpKernelInterface $httpKernel,
    protected \Closure $tracker,
    protected \Closure $settings,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    $start = microtime(TRUE);
    $is_chatbot = ServerTracker::isChatbot((string) $request->headers->get('User-Agent'));
    $response = $this->respond($request, $type, $catch, $is_chatbot);

    $header = $response->headers->get(self::HEADER);
    if ($header === NULL) {
      return $response;
    }
    $response->headers->remove(self::HEADER);

    $page = Json::decode((string) base64_decode($header));
    if ($type !== self::MAIN_REQUEST || !$request->isMethod('GET') || !is_array($page)) {
      return $response;
    }

    // For Matomo, a page that has not changed is a page like any other.
    $status = $response->getStatusCode() === 304 ? 200 : $response->getStatusCode();
    if ($is_chatbot) {
      $server_time = (int) round((microtime(TRUE) - $start) * 1000);
      $this->defer(fn () => ($this->tracker)()->trackChatbot($request, $page['title'], $status, $server_time));
    }
    elseif (isset($page['visit']) && ServerTracker::isVisitor($request)) {
      $this->defer(fn () => ($this->tracker)()->trackVisit($request, $page['title'], $status, $page['visit']));
    }

    return $response;
  }

  /**
   * Answers the request, and keeps the description of pages that are unchanged.
   *
   * The page cache removes it when it answers that the browser already has the
   * page, so that question is kept for the end.
   */
  protected function respond(Request $request, int $type, bool $catch, bool $is_chatbot): Response {
    $conditions = array_filter([
      'If-None-Match' => $request->headers->get('If-None-Match'),
      'If-Modified-Since' => $request->headers->get('If-Modified-Since'),
    ]);
    if (!$conditions || (!$is_chatbot && !($this->settings)()->usesServer())) {
      return $this->httpKernel->handle($request, $type, $catch);
    }

    foreach (array_keys($conditions) as $name) {
      $request->headers->remove($name);
    }
    $response = $this->httpKernel->handle($request, $type, $catch);
    $request->headers->add($conditions);
    // Like core, ask for both conditions.
    if (count($conditions) === 2 && $response->isOk()) {
      $response->isNotModified($request);
    }
    return $response;
  }

  /**
   * Runs a callback after the response, nobody waits for Matomo.
   */
  protected function defer(callable $callback): void {
    drupal_register_shutdown_function($callback);
  }

}
