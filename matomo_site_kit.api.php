<?php

/**
 * @file
 * Hooks provided by Matomo Site Kit.
 */

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Alters the page context pushed to the dataLayer.
 *
 * @param array $context
 *   Flat values keyed by dataLayer key. Never add personal data.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   Add the cache tags and contexts of every value added.
 */
function hook_matomo_site_kit_page_context_alter(array &$context, CacheableMetadata $cacheability): void {
  $node = \Drupal::routeMatch()->getParameter('node');
  if ($node instanceof NodeInterface && $node->hasField('field_department')) {
    $context['department'] = $node->get('field_department')->value;
    $cacheability->addCacheableDependency($node);
  }
}

/**
 * Alters the keys offered as values of custom dimensions.
 *
 * Declare here what hook_matomo_site_kit_page_context_alter() adds.
 *
 * @param array $keys
 *   Labels keyed by dataLayer key.
 */
function hook_matomo_site_kit_page_context_keys_alter(array &$keys): void {
  $keys['department'] = (string) t('Department');
}

/**
 * Declares events that the server notes during a request.
 *
 * Drupal sees them happen, then the next page or the server tracks them. Note
 * them with the service:
 * @code
 * \Drupal::service(VisitorEvents::class)->add('newsletter_subscribe', [
 *   'newsletter_name' => 'Weekly',
 * ]);
 * @endcode
 *
 * @param array $events
 *   Category and action of the Matomo events, keyed by the name of the event,
 *   which is also the one pushed to the dataLayer.
 *
 * @see \Drupal\matomo_site_kit\VisitorEvents::add()
 */
function hook_matomo_site_kit_events_alter(array &$events): void {
  $events['newsletter_subscribe'] = [
    'category' => 'Newsletter',
    'action' => 'Newsletter subscribe',
  ];
}

/**
 * Alters the user-provided data of logged in users.
 *
 * Drupal only knows their email address. Add here what your own account fields
 * hold, in the format that Google expects.
 *
 * @param array $user_data
 *   The data, such as sha256_email_address.
 * @param \Drupal\user\UserInterface $user
 *   The current user.
 *
 * @see https://support.google.com/google-ads/answer/13262500
 */
function hook_matomo_site_kit_user_data_alter(array &$user_data, UserInterface $user): void {
  // A phone number with its country code, such as +33612345678.
  if ($user->hasField('field_phone') && $phone = $user->get('field_phone')->value) {
    $user_data['sha256_phone_number'] = hash('sha256', $phone);
  }
}

/**
 * Tells Matomo which product or product category the page shows.
 *
 * Used by the classic tracking code and the tracking from the server. The
 * Matomo Site Kit Commerce module implements it for Drupal Commerce.
 *
 * @param array $view
 *   The sku, name, categories and price of a product, or only the categories on
 *   the page of a category. Empty on other pages.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   Add the cache tags and contexts of every value added.
 */
function hook_matomo_site_kit_ecommerce_view_alter(array &$view, CacheableMetadata $cacheability): void {
  $node = \Drupal::routeMatch()->getParameter('node');
  if ($node instanceof NodeInterface && $node->bundle() === 'book') {
    $view = [
      'sku' => $node->get('field_isbn')->value,
      'name' => $node->label(),
      'categories' => ['Books'],
      'price' => (float) $node->get('field_price')->value,
    ];
    $cacheability->addCacheableDependency($node);
  }
}
