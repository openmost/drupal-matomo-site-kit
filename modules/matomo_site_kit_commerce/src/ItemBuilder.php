<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit_commerce;

use Drupal\commerce\Context;
use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\PriceCalculatorInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\taxonomy\TermInterface;

/**
 * Describes products in the format of the GA4 items.
 *
 * Prices are those the customer pays, after promotions and without tax, so that
 * the value, the tax and the shipping add up to the total of the order.
 */
class ItemBuilder {

  /**
   * Field names that tell what a field is for.
   */
  protected const BRAND = '/brand|manufacturer|vendor|marque|hersteller|marca|merk/';
  protected const CATEGORY = '/categ|kateg|department|rayon|collection|product_type/';
  protected const NOT_CATEGORY = '/tag|brand|manufacturer|vendor|marque|hersteller|marca|merk/';

  public function __construct(
    protected EntityRepositoryInterface $entityRepository,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected PriceCalculatorInterface $priceCalculator,
    protected CurrentStoreInterface $currentStore,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Describes what the catalogue shows.
   *
   * @return array
   *   The item and its currency, or an empty array if it has no price.
   */
  public function fromEntity(PurchasableEntityInterface $entity, CacheableMetadata $cacheability): array {
    $price = $entity->getPrice();
    $store = $this->currentStore->getStore();
    $cacheability->addCacheableDependency($entity);
    $cacheability->addCacheContexts(['store', 'country']);
    // @phpstan-ignore booleanNot.alwaysFalse (a site may have no store yet)
    if (!$price || !$store) {
      return [];
    }

    $result = $this->priceCalculator->calculate($entity, '1', new Context($this->currentUser, $store), [
      'promotion' => 'promotion',
      'tax' => 'tax',
    ]);
    $net = (float) $result->getCalculatedPrice()->getNumber() - self::sum($result->getAdjustments(), ['tax']);
    return [
      'item' => $this->describe($entity, $cacheability) + $this->amounts($net, $result->getAdjustments(), 1, 1),
      'currency' => $result->getCalculatedPrice()->getCurrencyCode(),
    ];
  }

  /**
   * Describes a line of a cart or of an order.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $order_item
   *   The line.
   * @param float|null $quantity
   *   What has been added or removed, the quantity of the line by default.
   */
  public function fromOrderItem(OrderItemInterface $order_item, ?float $quantity = NULL): array {
    $entity = $order_item->getPurchasedEntity();
    $item = $entity ? $this->describe($entity, new CacheableMetadata()) : [
      'item_id' => (string) $order_item->getTitle(),
      'item_name' => (string) $order_item->getTitle(),
    ];
    $item += array_filter([
      'affiliation' => (string) $order_item->getOrder()?->getStore()?->label(),
      'coupon' => $this->coupon($order_item),
    ]);
    $line_quantity = (float) $order_item->getQuantity();
    return $item + $this->amounts($this->netTotal($order_item), $order_item->getAdjustments(), $line_quantity, $quantity ?? $line_quantity);
  }

  /**
   * Codes of the coupons that lower the price of a line.
   */
  protected function coupon(OrderItemInterface $order_item): string {
    $order = $order_item->getOrder();
    $promotions = array_map(static fn (Adjustment $adjustment): string => (string) $adjustment->getSourceId(), $order_item->getAdjustments(['promotion']));
    $codes = [];
    foreach ($promotions && $order?->hasField('coupons') ? $order->get('coupons')->referencedEntities() : [] as $coupon) {
      if (in_array((string) $coupon->get('promotion_id')->target_id, $promotions, TRUE)) {
        $codes[] = (string) $coupon->get('code')->value;
      }
    }
    return implode(',', $codes);
  }

  /**
   * Total of a line after promotions, without tax.
   */
  public function netTotal(OrderItemInterface $order_item): float {
    $total = $order_item->getAdjustedTotalPrice(['promotion']);
    return $total instanceof Price ? (float) $total->getNumber() - self::sum($order_item->getAdjustments(), ['tax'], TRUE) : 0.0;
  }

  /**
   * Adds up adjustments.
   *
   * @param \Drupal\commerce_order\Adjustment[] $adjustments
   *   The adjustments.
   * @param string[] $types
   *   The types to keep.
   * @param bool $only_included
   *   Whether to keep only those that the price already includes.
   */
  public static function sum(array $adjustments, array $types, bool $only_included = FALSE): float {
    $adjustments = array_filter($adjustments, static fn (Adjustment $adjustment): bool => in_array($adjustment->getType(), $types, TRUE) && (!$only_included || $adjustment->isIncluded()));
    return array_sum(array_map(static fn (Adjustment $adjustment): float => (float) $adjustment->getAmount()->getNumber(), $adjustments));
  }

  /**
   * Categories of an item, from the widest to the narrowest.
   *
   * @return string[]
   *   The names.
   */
  public static function categories(array $item): array {
    $keys = ['item_category', 'item_category2', 'item_category3', 'item_category4', 'item_category5'];
    return array_values(array_intersect_key($item, array_flip($keys)));
  }

  /**
   * Whether the terms of a vocabulary are the categories of some products.
   */
  public function isCategory(string $vocabulary): bool {
    foreach ($this->entityFieldManager->getFieldMapByFieldType('entity_reference')['commerce_product'] ?? [] as $name => $field) {
      foreach ($field['bundles'] as $bundle) {
        $settings = $this->entityFieldManager->getFieldDefinitions('commerce_product', $bundle)[$name]->getSettings();
        if (($settings['target_type'] ?? '') === 'taxonomy_term' && in_array($vocabulary, $settings['handler_settings']['target_bundles'] ?? [], TRUE)) {
          return !preg_match(self::NOT_CATEGORY, $name . ' ' . $vocabulary);
        }
      }
    }
    return FALSE;
  }

  /**
   * Price, discount and quantity of one or more pieces.
   *
   * @param float $total
   *   Total of the line after promotions, without tax.
   * @param \Drupal\commerce_order\Adjustment[] $adjustments
   *   Adjustments of the line.
   * @param float $line_quantity
   *   Quantity of the line.
   * @param float $quantity
   *   Quantity to describe.
   */
  protected function amounts(float $total, array $adjustments, float $line_quantity, float $quantity): array {
    $line_quantity = $line_quantity ?: 1;
    $amounts = ['price' => round($total / $line_quantity, 4)];
    // With prices that include the tax, the promotion includes it too.
    $gross = $total + self::sum($adjustments, ['tax'], TRUE);
    $promotion = self::sum($adjustments, ['promotion']) * ($gross > 0 ? $total / $gross : 1);
    if ($promotion < 0) {
      $amounts['discount'] = round(-$promotion / $line_quantity, 4);
    }
    // A weight or a length is not a whole number.
    return $amounts + ['quantity' => floor($quantity) === $quantity ? (int) $quantity : $quantity];
  }

  /**
   * Describes a product, without its price.
   */
  protected function describe(PurchasableEntityInterface $entity, CacheableMetadata $cacheability): array {
    $entity = $this->entityRepository->getTranslationFromContext($entity);
    $cacheability->addCacheableDependency($entity);
    $item = [
      'item_id' => (string) $entity->id(),
      'item_name' => (string) $entity->getOrderItemTitle(),
    ];

    if ($entity instanceof ProductVariationInterface) {
      $item['item_id'] = (string) $entity->getSku();
      $product = $entity->getProduct();
      if ($product instanceof ProductInterface) {
        $product = $this->entityRepository->getTranslationFromContext($product);
        $cacheability->addCacheableDependency($product);
        $item['item_name'] = (string) $product->label();
        $item['item_group_id'] = (string) $product->id();
        $item += $this->describeFields($product, $cacheability);
      }
      $attributes = array_map(fn ($value): string => (string) $this->entityRepository->getTranslationFromContext($value)->label(), $entity->getAttributeValues());
      if ($attributes) {
        $item['item_variant'] = implode(', ', $attributes);
      }
    }

    $this->moduleHandler->alter('matomo_site_kit_commerce_item', $item, $entity, $cacheability);
    return $item;
  }

  /**
   * Finds the brand and the categories in the fields of a product.
   */
  protected function describeFields(ProductInterface $product, CacheableMetadata $cacheability): array {
    $brand = [];
    $categories = [];
    foreach ($product->getFields(FALSE) as $name => $items) {
      if ($items->isEmpty() || $items->getFieldDefinition()->getFieldStorageDefinition()->isBaseField()) {
        continue;
      }
      $access = $items->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        continue;
      }

      $terms = $items instanceof EntityReferenceFieldItemListInterface ? $items->referencedEntities() : [];
      if (!$brand && preg_match(self::BRAND, $name)) {
        $label = $terms ? $this->entityRepository->getTranslationFromContext(reset($terms))->label() : $items->getString();
        $brand = ['item_brand' => (string) $label];
        $cacheability->addCacheableDependency(reset($terms) ?: $product);
        continue;
      }
      $terms = array_filter($terms, static fn ($term): bool => $term instanceof TermInterface);
      if ($terms && !preg_match(self::NOT_CATEGORY, $name . ' ' . reset($terms)->bundle())) {
        // The first field wins, unless the name of another one is clearer.
        $rank = preg_match(self::CATEGORY, $name . ' ' . reset($terms)->bundle()) ? 0 : 1;
        $categories[$rank] ??= array_values($terms);
      }
    }
    ksort($categories);
    return $brand + $this->describeCategories(reset($categories) ?: [], $cacheability);
  }

  /**
   * Lists the parents of the first term, or the terms if it has none.
   *
   * @param \Drupal\taxonomy\TermInterface[] $terms
   *   The terms of the product.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the names.
   */
  protected function describeCategories(array $terms, CacheableMetadata $cacheability): array {
    if (!$terms) {
      return [];
    }
    $parents = array_reverse($this->entityTypeManager->getStorage('taxonomy_term')->loadAllParents((int) $terms[0]->id()));
    $names = [];
    foreach (count($parents) > 1 ? $parents : $terms as $term) {
      $access = $term->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($term)->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $names[] = (string) $this->entityRepository->getTranslationFromContext($term)->label();
      }
    }

    $categories = [];
    foreach (array_slice($names, 0, 5) as $index => $name) {
      $categories['item_category' . ($index ? $index + 1 : '')] = $name;
    }
    return $categories;
  }

}
