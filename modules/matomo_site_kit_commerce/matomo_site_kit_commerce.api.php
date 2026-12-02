<?php

/**
 * @file
 * Hooks provided by Matomo Site Kit Commerce.
 */

use Drupal\commerce\PurchasableEntityInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Cache\CacheableMetadata;

/**
 * Alters the description of a product, in the format of GA4.
 *
 * Brand and categories are found from the name of the fields. Use this hook if
 * yours are elsewhere, or to add your own item parameters.
 *
 * @param array $item
 *   The item, without its price and quantity.
 * @param \Drupal\commerce\PurchasableEntityInterface $entity
 *   What is sold, usually a product variation.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   Add the cache tags and contexts of every value added.
 *
 * @see https://developers.google.com/analytics/devguides/collection/ga4/reference/events
 */
function hook_matomo_site_kit_commerce_item_alter(array &$item, PurchasableEntityInterface $entity, CacheableMetadata $cacheability): void {
  $product = $entity instanceof ProductVariationInterface ? $entity->getProduct() : NULL;
  if ($product && $product->hasField('field_maker')) {
    $item['item_brand'] = (string) $product->get('field_maker')->value;
    $cacheability->addCacheableDependency($product);
  }
}
