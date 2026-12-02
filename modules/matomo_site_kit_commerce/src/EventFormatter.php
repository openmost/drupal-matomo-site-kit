<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit_commerce;

use Drupal\Component\Serialization\Json;
use Drupal\matomo_site_kit\TrackingSettings;

/**
 * Writes the events in the language of the tracking method.
 *
 * With Tag Manager, these are pushes of the dataLayer. With the classic
 * tracking code, commands of the tracker. From the server, parameters of the
 * Matomo tracking API.
 */
class EventFormatter {

  /**
   * Action of the Matomo events, their category is Ecommerce.
   *
   * Views are missing: they would make every visit look active.
   */
  protected const ACTIONS = [
    'add_to_wishlist' => 'Add to wishlist',
    'add_to_cart' => 'Add to cart',
    'remove_from_cart' => 'Remove from cart',
    'begin_checkout' => 'Begin checkout',
    'add_shipping_info' => 'Add shipping info',
    'add_payment_info' => 'Add payment info',
    'purchase' => 'Purchase',
  ];

  public function __construct(protected TrackingSettings $settings) {}

  /**
   * Formats an event for the tracking method.
   *
   * @param array $event
   *   The event.
   * @param bool $with_order
   *   Whether the classic tracking code sends the order, or only the event.
   *
   * @return array[]
   *   What to send, in order. Empty if the tracking method has no use for it.
   */
  public function format(array $event, bool $with_order = TRUE): array {
    if ($this->settings->usesTagManager()) {
      unset($event['order']);
      $event['ecommerce'] = array_filter($event['ecommerce'], static fn (mixed $value): bool => $value !== NULL && $value !== '');
      // The object of the previous event would be merged with this one.
      return [['ecommerce' => NULL], $event];
    }

    $action = self::ACTIONS[$event['event']] ?? NULL;
    if ($action === NULL) {
      return [];
    }
    $formatted = $this->settings->usesServer()
      ? [['ca' => 1, 'e_c' => 'Ecommerce', 'e_a' => $action, 'e_n' => $event['event']]]
      : [['trackEvent', 'Ecommerce', $action, $event['event']]];
    return $with_order && $event['event'] === 'purchase'
      ? array_merge($formatted, $this->goal($event, $this->settings->usesServer()))
      : $formatted;
  }

  /**
   * Formats an order, or the content of a cart for the abandoned carts.
   *
   * The dataLayer has no equivalent of a cart, its events tell what changed.
   *
   * @param array $event
   *   A purchase, or an event about the whole cart.
   * @param bool $from_server
   *   Whether Drupal sends it, or the classic tracking code.
   *
   * @return array[]
   *   What to send, in order.
   */
  public function goal(array $event, bool $from_server): array {
    $ecommerce = $event['ecommerce'];
    $products = $this->products($ecommerce['items']);
    $total = $event['order']['total'] ?? $ecommerce['value'];
    $order = isset($event['order']) ? [
      'ec_id' => $ecommerce['transaction_id'],
      'ec_st' => $ecommerce['value'],
      'ec_tx' => $ecommerce['tax'],
      'ec_sh' => $ecommerce['shipping'],
      'ec_dt' => $event['order']['discount'],
    ] : [];
    if ($from_server) {
      return [['idgoal' => 0, 'revenue' => $total, 'ec_items' => Json::encode($products)] + $order];
    }
    $commands = array_map(static fn (array $product): array => ['addEcommerceItem', ...$product], $products);
    $commands[] = $order
      ? ['trackEcommerceOrder', $order['ec_id'], $total, ...array_values(array_slice($order, 1))]
      : ['trackEcommerceCartUpdate', $total];
    return $commands;
  }

  /**
   * Products in the format of Matomo, which keeps one line per SKU.
   *
   * @return array[]
   *   SKU, name, categories, unit price and quantity of each product.
   */
  protected function products(array $items): array {
    $products = [];
    foreach ($items as $item) {
      $product = [
        $item['item_id'],
        $item['item_name'],
        ItemBuilder::categories($item),
        $item['price'],
        $item['quantity'],
      ];
      if ($same = $products[$item['item_id']] ?? NULL) {
        $product[4] += $same[4];
        $product[3] = round(($item['price'] * $item['quantity'] + $same[3] * $same[4]) / $product[4], 4);
      }
      $products[$item['item_id']] = $product;
    }
    return array_values($products);
  }

}
