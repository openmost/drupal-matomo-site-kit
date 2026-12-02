<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit_commerce\EventSubscriber;

use Drupal\commerce_cart\CartProviderInterface;
use Drupal\commerce_cart\Event\CartEmptyEvent;
use Drupal\commerce_cart\Event\CartEvents;
use Drupal\commerce_cart\Event\CartOrderItemAddEvent;
use Drupal\commerce_cart\Event\CartOrderItemRemoveEvent;
use Drupal\commerce_cart\Event\CartOrderItemUpdateEvent;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_wishlist\Event\WishlistEntityAddEvent;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\matomo_site_kit\TrackingPolicy;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\matomo_site_kit_commerce\EventFormatter;
use Drupal\matomo_site_kit_commerce\ItemBuilder;
use Drupal\matomo_site_kit_commerce\OrderEvents;
use Drupal\matomo_site_kit_commerce\ServerOrders;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tracks the cart, the checkout and the order of the visitor.
 *
 * Without server-side tracking, the browser has to do it. A change of the cart
 * ends with a redirect, so it waits in the session, where the cart itself is,
 * for the next page. Pages of visitors who have a session are never in a shared
 * cache, and what is added here comes after the dynamic page cache.
 */
class CommerceSubscriber implements EventSubscriberInterface {

  /**
   * Session key of what the next page has to send.
   */
  public const SESSION_KEY = 'matomo_site_kit_commerce';

  /**
   * Requests without a page must not fill the session.
   */
  protected const MAX_PENDING = 50;

  /**
   * Changes of the cart during this request.
   *
   * @var array{0: \Drupal\commerce_order\Entity\OrderItemInterface, 1: float}[]
   */
  protected array $changes = [];

  /**
   * The cart that has changed.
   */
  protected ?OrderInterface $cart = NULL;

  /**
   * Products added to a wishlist during this request.
   *
   * @var array[]
   */
  protected array $wishes = [];

  public function __construct(
    protected TrackingSettings $settings,
    protected TrackingPolicy $policy,
    protected ItemBuilder $itemBuilder,
    protected OrderEvents $orderEvents,
    protected EventFormatter $formatter,
    protected ServerOrders $serverOrders,
    protected CartProviderInterface $cartProvider,
    protected RouteMatchInterface $routeMatch,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
    protected \Closure $tracker,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      CartEvents::CART_ORDER_ITEM_ADD => 'onAdd',
      CartEvents::CART_ORDER_ITEM_UPDATE => 'onUpdate',
      CartEvents::CART_ORDER_ITEM_REMOVE => 'onRemove',
      CartEvents::CART_EMPTY => 'onEmpty',
      // With the Commerce Wishlist module.
      'commerce_wishlist.entity.add' => 'onWish',
      // After the dynamic page cache, before the attachments are rendered.
      KernelEvents::RESPONSE => ['onRespond', 1],
    ];
  }

  /**
   * Notes what is added to the cart.
   */
  public function onAdd(CartOrderItemAddEvent $event): void {
    $this->note($event->getCart(), $event->getOrderItem(), (float) $event->getQuantity());
  }

  /**
   * Notes a new quantity.
   */
  public function onUpdate(CartOrderItemUpdateEvent $event): void {
    $difference = (float) $event->getOrderItem()->getQuantity() - (float) $event->getOriginalOrderItem()->getQuantity();
    $this->note($event->getCart(), $event->getOrderItem(), $difference);
  }

  /**
   * Notes what is removed from the cart.
   */
  public function onRemove(CartOrderItemRemoveEvent $event): void {
    $this->note($event->getCart(), $event->getOrderItem(), -(float) $event->getOrderItem()->getQuantity());
  }

  /**
   * Notes that the cart has been emptied.
   */
  public function onEmpty(CartEmptyEvent $event): void {
    foreach ($event->getOrderItems() as $order_item) {
      $this->note($event->getCart(), $order_item, -(float) $order_item->getQuantity());
    }
  }

  /**
   * Notes what is added to a wishlist.
   */
  public function onWish(WishlistEntityAddEvent $event): void {
    $is_own = (int) $event->getWishlist()->getOwnerId() === (int) $this->currentUser->id();
    if ($is_own && $this->requestStack->getMainRequest() && $this->isActive()) {
      $product = $this->itemBuilder->fromEntity($event->getEntity(), new CacheableMetadata());
      if ($product) {
        $quantity = (int) $event->getQuantity();
        $this->wishes[] = [
          'event' => 'add_to_wishlist',
          'ecommerce' => [
            'currency' => $product['currency'],
            'value' => round($product['item']['price'] * $quantity, 2),
            'items' => [['quantity' => $quantity] + $product['item']],
          ],
        ];
      }
    }
  }

  /**
   * Sends what happened, or leaves it for the next page.
   */
  public function onRespond(ResponseEvent $event): void {
    if (!$event->isMainRequest() || !$this->isActive()) {
      return;
    }
    $request = $event->getRequest();
    $response = $event->getResponse();
    $events = $this->takeChanges();

    // The address of the request does not matter for the changes of the cart,
    // but pages that are not tracked must not load anything.
    $is_page = $response instanceof HtmlResponse && $response->isOk() && $this->policy->isPageTrackable($this->settings->get('excluded_paths') ?? []);
    $events = array_merge($events, $is_page ? $this->describePage() : []);
    if ($this->settings->usesServer()) {
      $this->send($request, $this->format($events, TRUE));
      return;
    }
    $orders_from_server = $events && $this->serverOrders->accepts($request);
    if ($orders_from_server) {
      $orders = array_filter($events, static fn (array $event): bool => in_array($event['event'], ['cart', 'purchase'], TRUE));
      $this->send($request, array_merge(...array_map(fn (array $event): array => $this->formatter->goal($event, TRUE), array_values($orders))));
    }
    $messages = $this->format($events, !$orders_from_server);

    $session = $request->hasSession() ? $request->getSession() : NULL;
    if (!$is_page) {
      if ($messages && $session) {
        $session->set(self::SESSION_KEY, array_slice(array_merge($session->get(self::SESSION_KEY, []), $messages), -self::MAX_PENDING));
      }
      return;
    }
    $messages = array_merge($session?->get(self::SESSION_KEY, []) ?? [], $messages);
    if (!$messages) {
      return;
    }
    $session?->remove(self::SESSION_KEY);
    $response->addAttachments([
      'library' => ['matomo_site_kit_commerce/commerce'],
      'drupalSettings' => ['matomoSiteKit' => ['commerce' => ['messages' => ['visitor' => $messages]]]],
    ]);
    $response->headers->set('Cache-Control', 'no-store, private');
  }

  /**
   * Whether the current user is tracked.
   */
  protected function isActive(): bool {
    return $this->settings->isActive() && $this->policy->isUserTrackable($this->currentUser, $this->settings->get('excluded_roles') ?? []);
  }

  /**
   * Keeps a change until the end of the request, when prices are known.
   */
  protected function note(OrderInterface $cart, OrderItemInterface $order_item, float $quantity): void {
    // The cart may also be changed by an administrator or by a script.
    $is_own = $this->requestStack->getMainRequest() && (int) $cart->getCustomerId() === (int) $this->currentUser->id();
    if ($quantity && $is_own && $this->isActive()) {
      $this->cart = $cart;
      $this->changes[] = [$order_item, $quantity];
    }
  }

  /**
   * Describes the changes of the cart, then its new content.
   */
  protected function takeChanges(): array {
    $events = $this->wishes;
    $this->wishes = [];
    if (!$this->cart) {
      return $events;
    }
    // Taxes and promotions are on the lines of the cart, which may not be the
    // same objects as those of the changes.
    $lines = [];
    foreach ($this->cart->getItems() as $line) {
      $lines[$line->id()] = $line;
    }
    $items = ['add_to_cart' => [], 'remove_from_cart' => []];
    foreach ($this->changes as [$order_item, $quantity]) {
      $order_item = $lines[$order_item->id()] ?? $order_item;
      $items[$quantity > 0 ? 'add_to_cart' : 'remove_from_cart'][] = $this->itemBuilder->fromOrderItem($order_item, abs($quantity));
    }
    foreach (array_filter($items) as $name => $event_items) {
      $events[] = $this->orderEvents->fromItems($name, $this->cart, $event_items);
    }
    $events[] = $this->orderEvents->fromOrder('cart', $this->cart);
    $this->cart = NULL;
    $this->changes = [];
    return $events;
  }

  /**
   * Describes what the page itself tells about the cart.
   */
  protected function describePage(): array {
    $events = [];
    $route_name = $this->routeMatch->getRouteName();
    $order = $this->routeMatch->getParameter('commerce_order');
    if ($route_name === 'commerce_cart.page') {
      foreach ($this->cartProvider->getCarts() as $cart) {
        if ($cart->hasItems()) {
          $events[] = $this->orderEvents->fromOrder('view_cart', $cart);
        }
      }
    }
    elseif ($route_name === 'commerce_checkout.form' && $order instanceof OrderInterface) {
      $events = $this->orderEvents->checkout($order, (string) $this->routeMatch->getParameter('step'));
    }
    return $events;
  }

  /**
   * Formats events for the tracking method.
   *
   * @param array[] $events
   *   The events, a cart is not one but goes with them.
   * @param bool $with_orders
   *   Whether the tracking method sends the carts and orders.
   */
  protected function format(array $events, bool $with_orders): array {
    $messages = [];
    foreach ($events as $event) {
      if ($event['event'] !== 'cart') {
        $messages = array_merge($messages, $this->formatter->format($event, $with_orders));
      }
      elseif ($with_orders && !$this->settings->usesTagManager()) {
        $messages = array_merge($messages, $this->formatter->goal($event, $this->settings->usesServer()));
      }
    }
    return $messages;
  }

  /**
   * Sends requests to Matomo after the response, nobody waits for it.
   */
  protected function send(Request $request, array $messages): void {
    if ($messages) {
      drupal_register_shutdown_function(function () use ($request, $messages): void {
        foreach ($messages as $parameters) {
          ($this->tracker)()->trackAction($request, $parameters);
        }
      });
    }
  }

}
