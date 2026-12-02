<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit_commerce\Hook;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\ProductVariationStorageInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\TrackingPolicy;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\matomo_site_kit_commerce\EventFormatter;
use Drupal\matomo_site_kit_commerce\ItemBuilder;
use Drupal\taxonomy\TermInterface;
use Drupal\views\ViewExecutable;

/**
 * Describes the catalogue. These values are cached with the pages.
 */
class CommerceHooks {

  use StringTranslationTrait;

  /**
   * Longer lists would make the page heavy.
   */
  protected const MAX_LIST_ITEMS = 100;

  public function __construct(
    protected TrackingSettings $settings,
    protected TrackingPolicy $policy,
    protected ItemBuilder $itemBuilder,
    protected EventFormatter $formatter,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected RouteMatchInterface $routeMatch,
    protected AccountInterface $currentUser,
    protected MatomoConnection $connection,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name): string {
    if ($route_name !== 'help.page.matomo_site_kit_commerce') {
      return '';
    }
    return '<h2>' . $this->t('About') . '</h2><p>' . $this->t('Matomo Site Kit Commerce tracks the products, carts, checkouts and orders of Drupal Commerce. It follows the tracking method of Matomo Site Kit and has one option, in the Measurement tab of its settings: to send carts and orders from the server, next to the browser. With Tag Manager, it fills the dataLayer with the ecommerce events of Google Analytics 4. With the other methods, it fills the ecommerce reports of Matomo: turn ecommerce on in the settings of the Matomo site.') . '</p>';
  }

  /**
   * Implements hook_form_FORM_ID_alter() for the settings of Matomo Site Kit.
   */
  #[Hook('form_matomo_site_kit_settings_alter')]
  public function settingsFormAlter(array &$form): void {
    $has_token = $this->connection->hasToken();
    $form['features']['commerce_server'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Send carts and orders from the server'),
      '#description' => $has_token
        ? $this->t('Drupal sends them to Matomo next to the browser, so that an ad blocker or a closed tab does not hide an order. They join the visit of the browser. An order also sent by your container is counted once, unless Matomo anonymizes the order IDs. With a cookie banner, only for visitors who have accepted the cookies of Matomo. Needs the ID of the Matomo site.')
        : $this->t('Drupal sends them to Matomo next to the browser, so that an ad blocker or a closed tab does not hide an order. Needs an auth token, in the Reports in Drupal tab.'),
      '#disabled' => !$has_token,
      '#states' => [
        'visible' => [
          ':input[name="method"]' => [
            ['value' => TrackingSettings::METHOD_TAG_MANAGER],
            ['value' => TrackingSettings::METHOD_CLASSIC],
          ],
        ],
      ],
      '#config_target' => 'matomo_site_kit_commerce.settings:server',
    ];
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    $cacheability = CacheableMetadata::createFromRenderArray($attachments);
    $cacheability->addCacheableDependency($this->settings->config())->addCacheContexts(['route', 'user.roles']);
    if ($this->isTracked()) {
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['commerce']['queue'] = $this->settings->usesTagManager() ? $this->settings->dataLayerName() : '_paq';

    }
    if ($this->isTracked() && $this->settings->usesTagManager()) {
      // Any page may show a banner or, after an Ajax request, a list.
      $attachments['#attached']['library'][] = 'matomo_site_kit_commerce/commerce';
      $attachments['#attached']['drupalSettings']['matomoSiteKit']['commerce']['promotions'] = TRUE;
      if ($product = $this->currentProduct($cacheability)) {
        $attachments['#attached']['drupalSettings']['matomoSiteKit']['commerce']['messages']['product'] = $this->formatter->format([
          'event' => 'view_item',
          'ecommerce' => [
            'currency' => $product['currency'],
            'value' => $product['item']['price'],
            'items' => [$product['item']],
          ],
        ]);
      }
    }
    $cacheability->applyTo($attachments);
  }

  /**
   * Implements hook_views_post_render().
   *
   * The page tells whether it is tracked, the list may be cached apart.
   */
  #[Hook('views_post_render')]
  public function viewsPostRender(ViewExecutable $view, mixed &$output): void {
    if (!is_array($output)) {
      return;
    }
    $cacheability = CacheableMetadata::createFromRenderArray($output);
    $products = $this->listedProducts($view);
    if (!$products) {
      return;
    }
    $cacheability->addCacheableDependency($this->settings->config());
    if ($this->settings->isActive() && $this->settings->usesTagManager()) {
      $offset = (int) $view->getOffset() + (int) $view->getCurrentPage() * (int) $view->getItemsPerPage();
      $items = [];
      $links = [];
      $currency = NULL;
      foreach ($products as $index => $product) {
        $variation = $product instanceof ProductInterface ? $product->getDefaultVariation() : $product;
        $described = $variation ? $this->itemBuilder->fromEntity($variation, $cacheability) : [];
        if ($described) {
          $url = $product->toUrl()->toString(TRUE);
          $cacheability->addCacheableDependency($product)->addCacheableDependency($url);
          $items[] = ['index' => $offset + $index + 1] + $described['item'];
          $links[] = $url->getGeneratedUrl();
          $currency ??= $described['currency'];
        }
      }
      if ($items) {
        $list_id = $view->id() . '_' . $view->current_display;
        $output['#attached']['library'][] = 'matomo_site_kit_commerce/commerce';
        $output['#attached']['drupalSettings']['matomoSiteKit']['commerce']['lists'][$list_id] = [
          'links' => $links,
          'ecommerce' => [
            'item_list_id' => $list_id,
            'item_list_name' => trim(strip_tags((string) $view->getTitle())) ?: (string) $view->storage->label(),
            'currency' => $currency,
            'items' => $items,
          ],
        ];
      }
    }
    $cacheability->applyTo($output);
  }

  /**
   * Implements hook_matomo_site_kit_ecommerce_view_alter().
   */
  #[Hook('matomo_site_kit_ecommerce_view_alter')]
  public function ecommerceViewAlter(array &$view, CacheableMetadata $cacheability): void {
    $term = $this->routeMatch->getParameter('taxonomy_term');
    if ($product = $this->currentProduct($cacheability)) {
      $view = [
        'sku' => $product['item']['item_id'],
        'name' => $product['item']['item_name'],
        'categories' => ItemBuilder::categories($product['item']),
        'price' => $product['item']['price'],
      ];
    }
    elseif ($term instanceof TermInterface && $this->routeMatch->getRouteName() === 'entity.taxonomy_term.canonical' && $this->itemBuilder->isCategory($term->bundle())) {
      $term = $this->entityRepository->getTranslationFromContext($term);
      $cacheability->addCacheableDependency($term);
      $view = ['categories' => [(string) $term->label()]];
    }
  }

  /**
   * Implements hook_matomo_site_kit_page_context_alter().
   */
  #[Hook('matomo_site_kit_page_context_alter')]
  public function pageContextAlter(array &$context): void {
    $page_type = match ($this->routeMatch->getRouteName()) {
      'entity.commerce_product.canonical' => 'product',
      'commerce_cart.page' => 'cart',
      'commerce_checkout.form' => $this->routeMatch->getParameter('step') === 'complete' ? 'purchase' : 'checkout',
      default => NULL,
    };
    if ($page_type) {
      $context['page_type'] = $page_type;
    }
  }

  /**
   * Whether the browser tracks this page.
   */
  protected function isTracked(): bool {
    return $this->settings->isActive()
      && !$this->settings->usesServer()
      && $this->policy->isPageTrackable($this->settings->get('excluded_paths') ?? [])
      && $this->policy->isUserTrackable($this->currentUser, $this->settings->get('excluded_roles') ?? []);
  }

  /**
   * Describes the product of the page, with the variation of its address.
   */
  protected function currentProduct(CacheableMetadata $cacheability): array {
    $product = $this->routeMatch->getParameter('commerce_product');
    if (!$product instanceof ProductInterface || $this->routeMatch->getRouteName() !== 'entity.commerce_product.canonical') {
      return [];
    }
    $cacheability->addCacheableDependency($product)->addCacheContexts(['url.query_args:v']);
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    assert($storage instanceof ProductVariationStorageInterface);
    $variation = $storage->loadFromContext($product);
    return $variation ? $this->itemBuilder->fromEntity($variation, $cacheability) : [];
  }

  /**
   * The products that a view shows, from the database or from Search API.
   *
   * @return (\Drupal\commerce_product\Entity\ProductInterface|\Drupal\commerce_product\Entity\ProductVariationInterface)[]
   *   The products or the variations.
   */
  protected function listedProducts(ViewExecutable $view): array {
    $products = [];
    foreach (array_slice($view->result, 0, self::MAX_LIST_ITEMS) as $row) {
      // Search API has its own objects.
      $entity = isset($row->_object) ? $row->_object->getValue() : $row->_entity;
      if ($entity instanceof ProductInterface || $entity instanceof ProductVariationInterface) {
        $products[] = $this->entityRepository->getTranslationFromContext($entity);
      }
    }
    return $products;
  }

}
