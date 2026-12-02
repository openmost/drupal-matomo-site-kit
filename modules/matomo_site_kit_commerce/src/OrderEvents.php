<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit_commerce;

use Drupal\commerce_checkout\CheckoutOrderManagerInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowWithPanesInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\matomo_site_kit\PageData;
use Drupal\matomo_site_kit\TrackingSettings;

/**
 * Describes what happens to a cart until it becomes a paid order.
 *
 * An event is an array with the GA4 name in "event", the GA4 parameters in
 * "ecommerce", and other dataLayer keys.
 */
class OrderEvents {

  /**
   * How long a step of an order is known to be tracked.
   */
  protected const LIFETIME = 30 * 86400;

  /**
   * Older orders have been tracked, or were placed before this module.
   */
  protected const PURCHASE_LIFETIME = 86400;

  public function __construct(
    protected ItemBuilder $itemBuilder,
    protected TrackingSettings $settings,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CheckoutOrderManagerInterface $checkoutOrderManager,
    protected KeyValueExpirableFactoryInterface $keyValue,
    protected TimeInterface $time,
  ) {}

  /**
   * An event about the whole cart.
   */
  public function fromOrder(string $name, OrderInterface $order, array $values = []): array {
    $total = 0.0;
    $items = [];
    foreach ($order->getItems() as $order_item) {
      $total += $this->itemBuilder->netTotal($order_item);
      $items[] = $this->itemBuilder->fromOrderItem($order_item);
    }
    return [
      'event' => $name,
      'ecommerce' => $values + [
        'currency' => $this->currency($order),
        'value' => round($total, 2),
        'coupon' => $this->coupons($order),
        'items' => $items,
      ],
    ];
  }

  /**
   * An event about some items of the cart.
   */
  public function fromItems(string $name, OrderInterface $order, array $items): array {
    $value = array_sum(array_map(static fn (array $item): float => $item['price'] * $item['quantity'], $items));
    return [
      'event' => $name,
      'ecommerce' => [
        'currency' => $this->currency($order),
        'value' => round($value, 2),
        'items' => $items,
      ],
    ];
  }

  /**
   * Events of a page of the checkout, each is returned once per order.
   *
   * @return array[]
   *   The events.
   */
  public function checkout(OrderInterface $order, string $step): array {
    $is_complete = $step === 'complete';
    if ($is_complete && ($order->getState()->getId() === 'draft' || $order->getPlacedTime() < $this->time->getRequestTime() - self::PURCHASE_LIFETIME)) {
      return [];
    }

    $events = [];
    if ($this->isFirst($order, 'begin_checkout')) {
      $events[] = $this->fromOrder('begin_checkout', $order);
    }
    $shipping_tier = $this->shippingTier($order);
    if ($shipping_tier !== '' && $this->isPast($order, 'shipping_information', $step) && $this->isFirst($order, 'add_shipping_info')) {
      $events[] = $this->fromOrder('add_shipping_info', $order, ['shipping_tier' => $shipping_tier]);
    }
    $payment_type = $this->paymentType($order);
    if ($payment_type !== '' && $this->isPast($order, 'payment_information', $step) && $this->isFirst($order, 'add_payment_info')) {
      $events[] = $this->fromOrder('add_payment_info', $order, ['payment_type' => $payment_type]);
    }
    if ($is_complete && $this->isFirst($order, 'purchase')) {
      $events[] = $this->purchase($order, array_filter([
        'shipping_tier' => $shipping_tier,
        'payment_type' => $payment_type,
      ]));
    }
    return $events;
  }

  /**
   * The purchase, with the amounts that Matomo asks for.
   */
  protected function purchase(OrderInterface $order, array $values): array {
    $adjustments = $order->collectAdjustments();
    $items_tax = 0.0;
    foreach ($order->getItems() as $order_item) {
      $items_tax += ItemBuilder::sum($order_item->getAdjustments(), ['tax'], TRUE);
    }
    // The shipping price may include a tax, like the price of the items.
    $shipping_tax = ItemBuilder::sum($adjustments, ['tax'], TRUE) - $items_tax;
    $shipping = ItemBuilder::sum($adjustments, ['shipping', 'shipping_promotion']);

    $event = $this->fromOrder('purchase', $order, [
      'transaction_id' => (string) ($order->getOrderNumber() ?: $order->id()),
      'affiliation' => (string) $order->getStore()?->label(),
      'tax' => round(ItemBuilder::sum($adjustments, ['tax']), 2),
      'shipping' => round($shipping - ($shipping > 0 ? $shipping_tax : 0), 2),
      'customer_type' => $this->isReturningCustomer($order) ? 'returning' : 'new',
    ] + $values);
    $event['order'] = [
      'total' => round((float) $order->getTotalPrice()?->getNumber(), 2),
      'discount' => round(-ItemBuilder::sum($adjustments, ['promotion', 'shipping_promotion']), 2),
    ];
    if ($this->settings->get('user_data') && $email = $order->getEmail()) {
      $event['user_data'] = ['sha256_email_address' => PageData::hashEmail($email)];
    }
    return $event;
  }

  /**
   * Whether a step of an order has not been tracked yet, and notes that it is.
   */
  protected function isFirst(OrderInterface $order, string $event): bool {
    return $this->keyValue->get('matomo_site_kit_commerce')->setWithExpireIfNotExists($order->id() . ':' . $event, 1, self::LIFETIME);
  }

  /**
   * Whether the customer has left the step that holds a pane of the checkout.
   */
  protected function isPast(OrderInterface $order, string $pane, string $step): bool {
    $flow = $this->checkoutOrderManager->getCheckoutFlow($order)->getPlugin();
    if (!$flow instanceof CheckoutFlowWithPanesInterface) {
      return $step === 'complete';
    }
    $steps = array_keys($flow->getSteps());
    $pane_step = ($flow->getPanes()[$pane] ?? NULL)?->getStepId();
    $position = array_search($pane_step, $steps, TRUE);
    return $step === 'complete' || ($position !== FALSE && array_search($step, $steps, TRUE) > $position);
  }

  /**
   * Whether the customer has already placed an order.
   */
  protected function isReturningCustomer(OrderInterface $order): bool {
    if (!$order->getEmail()) {
      return FALSE;
    }
    return (bool) $this->entityTypeManager->getStorage('commerce_order')->getQuery()
      ->accessCheck(FALSE)
      ->condition('mail', $order->getEmail())
      ->condition('order_id', $order->id(), '<>')
      ->condition('placed', 0, '>')
      ->condition('state', 'canceled', '<>')
      ->range(0, 1)
      ->execute();
  }

  /**
   * Name of the payment gateway, such as "Credit card".
   */
  protected function paymentType(OrderInterface $order): string {
    $gateway = $order->hasField('payment_gateway') ? $order->get('payment_gateway')->entity : NULL;
    return $gateway instanceof PaymentGatewayInterface ? (string) $gateway->getPlugin()->getDisplayLabel() : '';
  }

  /**
   * Name of the shipping method, with the Commerce Shipping module.
   */
  protected function shippingTier(OrderInterface $order): string {
    $names = [];
    foreach ($order->hasField('shipments') ? $order->get('shipments')->referencedEntities() : [] as $shipment) {
      $names[] = (string) $shipment->get('shipping_method')->entity?->label();
    }
    return implode(', ', array_unique(array_filter($names)));
  }

  /**
   * Codes of the coupons, NULL without the Commerce Promotion module.
   */
  protected function coupons(OrderInterface $order): ?string {
    $coupons = $order->hasField('coupons') ? $order->get('coupons')->referencedEntities() : [];
    return implode(',', array_map(static fn ($coupon): string => (string) $coupon->get('code')->value, $coupons)) ?: NULL;
  }

  /**
   * Currency of the order, or of its store while it is empty.
   */
  protected function currency(OrderInterface $order): string {
    return (string) ($order->getTotalPrice()?->getCurrencyCode() ?? $order->getStore()?->getDefaultCurrencyCode());
  }

}
