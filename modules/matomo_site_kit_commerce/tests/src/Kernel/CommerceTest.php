<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit_commerce\Kernel;

use Drupal\commerce_cart\CartManagerInterface;
use Drupal\commerce_cart\CartProviderInterface;
use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_store\Entity\Store;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Core\Render\HtmlResponse;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit_commerce\EventFormatter;
use Drupal\matomo_site_kit_commerce\EventSubscriber\CommerceSubscriber;
use Drupal\matomo_site_kit_commerce\Hook\CommerceHooks;
use Drupal\matomo_site_kit_commerce\ItemBuilder;
use Drupal\matomo_site_kit_commerce\OrderEvents;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\matomo_site_kit\Kernel\MatomoSiteKitKernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use GuzzleHttp\Psr7\Response as MatomoResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests the tracking of Drupal Commerce.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit_commerce\EventSubscriber\CommerceSubscriber
 * @group matomo_site_kit
 */
#[CoversClass(CommerceSubscriber::class)]
#[CoversClass(CommerceHooks::class)]
#[CoversClass(EventFormatter::class)]
#[CoversClass(ItemBuilder::class)]
#[CoversClass(OrderEvents::class)]
#[Group('matomo_site_kit')]
#[RunTestsInSeparateProcesses]
class CommerceTest extends MatomoSiteKitKernelTestBase {

  protected const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:145.0) Gecko/20100101 Firefox/145.0';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'address',
    'commerce',
    'commerce_cart',
    'commerce_checkout',
    'commerce_number_pattern',
    'commerce_order',
    'commerce_price',
    'commerce_product',
    'commerce_store',
    'datetime',
    'entity',
    'entity_reference_revisions',
    'inline_entity_form',
    'matomo_site_kit_commerce',
    'matomo_site_kit_commerce_test',
    'options',
    'path',
    'profile',
    'state_machine',
    'token',
    'views',
  ];

  /**
   * The store.
   */
  protected StoreInterface $store;

  /**
   * A product with one variation.
   */
  protected Product $product;

  /**
   * The session of the visitor.
   */
  protected Session $session;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!isset((new ExtensionDiscovery(DRUPAL_ROOT, FALSE, []))->scan('module')['commerce'])) {
      $this->markTestSkipped('Drupal Commerce is not available.');
    }
    parent::setUp();
    $entity_types = [
      'commerce_currency', 'commerce_store', 'profile', 'commerce_order', 'commerce_order_item',
      'commerce_product', 'commerce_product_variation',
    ];
    foreach ($entity_types as $entity_type) {
      $this->installEntitySchema($entity_type);
    }
    $this->installSchema('commerce_number_pattern', ['commerce_number_pattern_sequence']);
    $this->installConfig([
      'commerce_store', 'commerce_order', 'commerce_product', 'commerce_cart', 'commerce_checkout',
    ]);
    $this->container->get('commerce_price.currency_importer')->import('EUR');
    $this->store = Store::create([
      'type' => 'online',
      'name' => 'Museum shop',
      'mail' => 'shop@example.com',
      'default_currency' => 'EUR',
      'address' => ['country_code' => 'FR'],
      'billing_countries' => ['FR'],
      'is_default' => TRUE,
    ]);
    $this->store->save();

    Vocabulary::create(['vid' => 'department', 'name' => 'Department'])->save();
    $parent = Term::create(['vid' => 'department', 'name' => 'Books']);
    $parent->save();
    $child = Term::create(['vid' => 'department', 'name' => 'History', 'parent' => $parent->id()]);
    $child->save();
    $this->addField('field_department', 'entity_reference', ['target_type' => 'taxonomy_term'], [
      'handler_settings' => ['target_bundles' => ['department' => 'department']],
    ]);
    $this->addField('field_brand', 'string');
    $role = Role::load(RoleInterface::ANONYMOUS_ID);
    $role->grantPermission('view commerce_product')->grantPermission('access checkout')->save();

    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => 'BOOK-1',
      'price' => new Price('12', 'EUR'),
    ]);
    $variation->save();
    $this->product = Product::create([
      'type' => 'default',
      'title' => 'History of the "tram"',
      'stores' => [$this->store],
      'variations' => [$variation],
      'field_department' => $child,
      'field_brand' => 'City press',
    ]);
    $this->product->save();

    $this->session = new Session(new MockArraySessionStorage());
    // Commerce remembers the store of a request, the first one had none.
    $request = Request::create('/');
    $request->setSession($this->session);
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Adds a field to the products.
   */
  protected function addField(string $name, string $type, array $storage_settings = [], array $settings = []): void {
    FieldStorageConfig::create([
      'entity_type' => 'commerce_product',
      'field_name' => $name,
      'type' => $type,
      'settings' => $storage_settings,
    ])->save();
    FieldConfig::create([
      'entity_type' => 'commerce_product',
      'bundle' => 'default',
      'field_name' => $name,
      'settings' => $settings,
    ])->save();
  }

  /**
   * The product as it is expected in the events.
   */
  protected function item(int $quantity = 1, array $values = []): array {
    return $values + [
      'item_id' => 'BOOK-1',
      'item_name' => 'History of the "tram"',
      'item_group_id' => '1',
      'item_brand' => 'City press',
      'item_category' => 'Books',
      'item_category2' => 'History',
      'price' => 12.0,
      'quantity' => $quantity,
    ];
  }

  /**
   * The cart of the visitor, with some pieces of the product.
   */
  protected function cart(int $quantity): OrderInterface {
    $provider = $this->container->get(CartProviderInterface::class);
    $cart = $provider->getCart('default', $this->store) ?? $provider->createCart('default', $this->store);
    $this->container->get(CartManagerInterface::class)->addEntity($cart, $this->product->getDefaultVariation(), (string) $quantity);
    return $cart;
  }

  /**
   * What the module adds to the response of the current request.
   */
  protected function messages(Response $response): array {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->headers->set('User-Agent', self::FIREFOX);
    $event = new ResponseEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    $this->container->get('matomo_site_kit_commerce.subscriber')->onRespond($event);
    $attachments = method_exists($response, 'getAttachments') ? $response->getAttachments() : [];
    return $attachments['drupalSettings']['matomoSiteKit']['commerce']['messages']['visitor'] ?? [];
  }

  /**
   * The messages of a page that a visitor sees.
   */
  protected function page(string $route_name = '<front>', array $parameters = []): array {
    $route = $this->container->get('router.route_provider')->getRouteByName($route_name);
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->attributes->add($parameters + ['_route' => $route_name, '_route_object' => $route]);
    $request->attributes->set('_raw_variables', new InputBag(array_map(static fn ($value) => is_object($value) ? $value->id() : $value, $parameters)));
    $this->container->get('current_route_match')->resetRouteMatch();
    return $this->messages(new HtmlResponse());
  }

  /**
   * Products and categories, on their own page.
   */
  public function testCatalogue(): void {
    $path = $this->product->toUrl()->toString();
    $settings = $this->drupalSettings($path)['commerce'];
    $this->assertSame('_mtm', $settings['queue']);
    $this->assertEquals([
      ['ecommerce' => NULL],
      [
        'event' => 'view_item',
        'ecommerce' => ['currency' => 'EUR', 'value' => 12, 'items' => [$this->item()]],
      ],
    ], $settings['messages']['product']);
    $this->assertSame('product', $this->pageContext($path)['page_type']);

    $this->configure(['method' => 'classic']);
    $this->assertStringContainsString('_paq.push(["setEcommerceView","BOOK-1","History of the \u0022tram\u0022",["Books","History"],12', $this->snippet($path));
    $this->assertStringContainsString('_paq.push(["setEcommerceView",false,false,["History"],false]);_paq.push(["trackPageView"]);', $this->snippet('/taxonomy/term/2'));
    $this->assertStringNotContainsString('setEcommerceView', $this->snippet('/user/login'));
    $this->assertArrayNotHasKey('messages', $this->drupalSettings($path)['commerce']);

    $this->configure(['method' => 'tag_manager', 'excluded_paths' => ['/product/*']]);
    $this->assertSame([], $this->drupalSettings($path));
  }

  /**
   * The products of a view are a list.
   */
  public function testList(): void {
    $view = $this->createView();
    $output = $view->preview('default');
    $this->assertCount(1, $view->result);
    $list = reset($output['#attached']['drupalSettings']['matomoSiteKit']['commerce']['lists']);
    $this->assertSame([$this->product->toUrl()->toString()], $list['links']);
    $this->assertSame('catalogue_default', $list['ecommerce']['item_list_id']);
    $this->assertSame('Our books', $list['ecommerce']['item_list_name']);
    $this->assertEquals([['index' => 1] + $this->item()], $list['ecommerce']['items']);
    $this->assertContains('commerce_product:' . $this->product->id(), $output['#cache']['tags']);

    $this->configure(['method' => 'classic']);
    $output = $this->createView()->preview('default');
    $this->assertArrayNotHasKey('commerce', $output['#attached']['drupalSettings']['matomoSiteKit'] ?? []);
  }

  /**
   * A list of products.
   */
  protected function createView(): ViewExecutable {
    $storage = $this->container->get('entity_type.manager')->getStorage('view');
    $view = $storage->load('catalogue') ?? $storage->create([
      'id' => 'catalogue',
      'label' => 'Catalogue',
      'base_table' => 'commerce_product_field_data',
      'base_field' => 'product_id',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [
            'title' => 'Our books',
            'row' => ['type' => 'entity:commerce_product'],
          ],
        ],
      ],
    ]);
    $view->save();
    return Views::getView('catalogue');
  }

  /**
   * Changes of the cart wait for the next page.
   */
  public function testCart(): void {
    $cart = $this->cart(2);
    $this->assertSame([], $this->messages(new Response('', 302)));
    $expected = [
      ['ecommerce' => NULL],
      [
        'event' => 'add_to_cart',
        'ecommerce' => [
          'currency' => 'EUR',
          'value' => 24.0,
          'items' => [$this->item(2, ['affiliation' => 'Museum shop'])],
        ],
      ],
    ];
    $this->assertEquals($expected, $this->page());
    $this->assertSame([], $this->page(), 'Nothing is sent twice.');

    $manager = $this->container->get(CartManagerInterface::class);
    [$order_item] = $cart->getItems();
    $order_item->setQuantity('5');
    $manager->updateOrderItem($cart, $order_item);
    $messages = $this->page();
    $this->assertSame(['add_to_cart', 3], $this->quantity($messages));

    $order_item->setQuantity('1');
    $manager->updateOrderItem($cart, $order_item);
    $messages = $this->page();
    $this->assertSame(['remove_from_cart', 4], $this->quantity($messages));

    $this->assertSame('view_cart', $this->page('commerce_cart.page')[1]['event']);

    $manager->emptyCart($cart);
    $this->assertSame('remove_from_cart', $this->page()[1]['event']);

    // Somebody else changes the cart.
    $cart->setCustomerId((int) $this->createUser()->id());
    $manager->addEntity($cart, $this->product->getDefaultVariation());
    $this->assertSame([], $this->page());
  }

  /**
   * Name and quantity of the first event.
   */
  protected function quantity(array $messages): array {
    return [$messages[1]['event'], $messages[1]['ecommerce']['items'][0]['quantity']];
  }

  /**
   * The classic code sends events and the content of the cart.
   */
  public function testClassicCart(): void {
    $this->configure(['method' => 'classic']);
    $cart = $this->cart(2);
    $product = ['BOOK-1', 'History of the "tram"', ['Books', 'History'], 12.0, 2];
    $this->assertEquals([
      ['trackEvent', 'Ecommerce', 'Add to cart', 'add_to_cart'],
      ['addEcommerceItem', ...$product],
      ['trackEcommerceCartUpdate', 24.0],
    ], $this->page());
    $this->assertSame([], $this->page('commerce_cart.page'), 'Looking at the cart is not an interaction.');

    $this->container->get(CartManagerInterface::class)->emptyCart($cart);
    $this->assertEquals([
      ['trackEvent', 'Ecommerce', 'Remove from cart', 'remove_from_cart'],
      ['trackEcommerceCartUpdate', 0.0],
    ], $this->page());

    $this->configure(['method' => 'classic', 'excluded_roles' => ['anonymous']]);
    $this->cart(1);
    $this->assertSame([], $this->page());
  }

  /**
   * Places the order of the visitor, with a tax, a promotion and shipping.
   */
  protected function placeOrder(OrderInterface $order): void {
    $order->setEmail('Jane.Doe@gmail.com');
    [$order_item] = $order->getItems();
    // Two pieces at 12, minus 4, with a tax of 20% in the price.
    $order_item->addAdjustment(new Adjustment([
      'type' => 'promotion',
      'label' => 'Opening',
      'amount' => new Price('-4', 'EUR'),
      'source_id' => '1',
      'locked' => TRUE,
    ]));
    $order_item->addAdjustment(new Adjustment([
      'type' => 'tax',
      'label' => 'VAT',
      'amount' => new Price('3.33', 'EUR'),
      'source_id' => 'fr|default|standard',
      'included' => TRUE,
      'locked' => TRUE,
    ]));
    $order_item->save();
    $order->addAdjustment(new Adjustment([
      'type' => 'shipping',
      'label' => 'Shipping',
      'amount' => new Price('5', 'EUR'),
      'source_id' => '1',
      'locked' => TRUE,
    ]));
    $order->getState()->applyTransitionById('place');
    $order->save();
  }

  /**
   * The checkout, then the order, are tracked once.
   */
  public function testCheckout(): void {
    $order = $this->cart(2);
    $this->page();

    $messages = $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'order_information']);
    $this->assertSame(['begin_checkout'], array_column($messages, 'event'));
    $this->assertSame([], $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'review']));
    $this->assertSame([], $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'complete']), 'The order is not placed.');

    $this->configure(['user_data' => TRUE]);
    $this->placeOrder($order);
    $complete = ['commerce_order' => $order, 'step' => 'complete'];
    $messages = $this->page('commerce_checkout.form', $complete);
    $line = ['affiliation' => 'Museum shop', 'price' => 8.335, 'discount' => 1.667];
    $this->assertEquals([
      ['ecommerce' => NULL],
      [
        'event' => 'purchase',
        'ecommerce' => [
          'transaction_id' => $order->getOrderNumber(),
          'affiliation' => 'Museum shop',
          'tax' => 3.33,
          'shipping' => 5.0,
          'customer_type' => 'new',
          'currency' => 'EUR',
          'value' => 16.67,
          'items' => [$this->item(2, $line)],
        ],
        'user_data' => ['sha256_email_address' => hash('sha256', 'janedoe@gmail.com')],
      ],
    ], $messages);
    $ecommerce = $messages[1]['ecommerce'];
    $this->assertEqualsWithDelta((float) $order->getTotalPrice()->getNumber(), $ecommerce['value'] + $ecommerce['tax'] + $ecommerce['shipping'], 0.001);
    $this->assertSame([], $this->page('commerce_checkout.form', $complete), 'Reloading the page does not repeat the order.');

    // The next order of the same person.
    $this->configure(['method' => 'classic']);
    $order = $this->cart(2);
    $this->page();
    $this->placeOrder($order);
    $this->assertEquals([
      ['trackEvent', 'Ecommerce', 'Begin checkout', 'begin_checkout'],
      ['trackEvent', 'Ecommerce', 'Purchase', 'purchase'],
      ['addEcommerceItem', 'BOOK-1', 'History of the "tram"', ['Books', 'History'], 8.335, 2],
      ['trackEcommerceOrder', $order->getOrderNumber(), 25.0, 16.67, 3.33, 5.0, 4.0],
    ], $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'complete']));
  }

  /**
   * An old order is not a purchase of today.
   */
  public function testOldOrder(): void {
    $order = $this->cart(1);
    $this->page();
    $this->placeOrder($order);
    $order->setPlacedTime(time() - 3 * 86400)->save();
    $this->assertSame([], $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'complete']));
  }

  /**
   * The server does not wait for the next page.
   */
  public function testServer(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->configure(['method' => 'server']);
    $this->matomo->append(...array_fill(0, 4, new MatomoResponse()));

    $order = $this->cart(2);
    $this->assertSame([], $this->messages(new Response('', 302)));
    $this->runShutdownFunctions();
    [$event, $cart] = $this->matomoParameters();
    $this->assertSame('add_to_cart', $event['e_n']);
    $this->assertSame('0', $cart['idgoal']);
    $this->assertSame('24', $cart['revenue']);
    $this->assertSame('[["BOOK-1","History of the \u0022tram\u0022",["Books","History"],12,2]]', str_replace('12.0', '12', $cart['ec_items']));
    $this->assertArrayNotHasKey('ec_id', $cart);

    $this->placeOrder($order);
    $this->keyValueMark($order, 'begin_checkout');
    $this->matomoRequests = [];
    $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'complete']);
    $this->runShutdownFunctions();
    [$event, $purchase] = $this->matomoParameters();
    $this->assertSame('purchase', $event['e_n']);
    $this->assertSame([$order->getOrderNumber(), '25', '16.67', '3.33', '5', '4'], array_map(static fn (string $key): string => $purchase[$key], [
      'ec_id', 'revenue', 'ec_st', 'ec_tx', 'ec_sh', 'ec_dt',
    ]));

    // The page of the product tells which product it is.
    $this->matomoRequests = [];
    $this->matomo->append(new MatomoResponse());
    $request = Request::create($this->product->toUrl()->toString());
    $request->headers->set('User-Agent', self::FIREFOX);
    $this->handle($request);
    $this->runShutdownFunctions();
    [$visit] = $this->matomoParameters();
    $this->assertSame(['BOOK-1', '["Books","History"]', '12'], [$visit['_pks'], $visit['_pkc'], $visit['_pkp']]);
  }

  /**
   * The server can send carts and orders next to the browser.
   */
  public function testServerOrders(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->config('matomo_site_kit_commerce.settings')->set('server', TRUE)->save();
    $this->configure(['method' => 'classic', 'consent_mode' => 'require_consent']);
    $this->matomo->append(...array_fill(0, 3, new MatomoResponse()));
    $request = $this->container->get('request_stack')->getCurrentRequest();

    // Without the cookie of the tracker, nobody knows whether they accepted.
    $order = $this->cart(2);
    $this->assertContains(['trackEcommerceCartUpdate', 24.0], $this->page());
    $this->runShutdownFunctions();
    $this->assertSame([], $this->matomoRequests);

    $request->cookies->set('_pk_id_3_1fff', '0123456789abcdef.1796251156.');
    $this->placeOrder($order);
    $this->assertEquals([
      ['trackEvent', 'Ecommerce', 'Begin checkout', 'begin_checkout'],
      ['trackEvent', 'Ecommerce', 'Purchase', 'purchase'],
    ], $this->page('commerce_checkout.form', ['commerce_order' => $order, 'step' => 'complete']));
    $this->runShutdownFunctions();
    [$purchase] = $this->matomoParameters();
    $expected = ['0123456789abcdef', $order->getOrderNumber(), '25'];
    $this->assertSame($expected, [$purchase['cid'], $purchase['ec_id'], $purchase['revenue']]);

    // The dataLayer stays complete.
    $this->configure(['method' => 'tag_manager']);
    $this->matomoRequests = [];
    $this->cart(1);
    $this->assertSame('add_to_cart', $this->page()[1]['event']);
    $this->runShutdownFunctions();
    $this->assertCount(1, $this->matomoRequests);

    // The visitor objects.
    $this->matomoRequests = [];
    $request->cookies->set('mtm_consent_removed', '1');
    $this->cart(1);
    $this->page();
    $this->runShutdownFunctions();
    $this->assertSame([], $this->matomoRequests);
  }

  /**
   * With hybrid tracking, every order is sent, the full data with consent.
   */
  public function testServerOrdersHybrid(): void {
    $this->container->get(MatomoConnection::class)->setToken('secret');
    $this->config('matomo_site_kit_commerce.settings')->set('server', TRUE)->save();
    $this->configure(['method' => 'classic', 'consent_mode' => 'hybrid']);
    $this->matomo->append(...array_fill(0, 2, new MatomoResponse()));
    $request = $this->container->get('request_stack')->getCurrentRequest();

    $this->cart(1);
    $this->page();
    $this->runShutdownFunctions();
    [$cart] = $this->matomoParameters();
    $this->assertArrayNotHasKey('consent', $cart);

    $this->matomoRequests = [];
    $request->cookies->set('mtm_measurement_consent', '1796251156000');
    $this->cart(1);
    $this->page();
    $this->runShutdownFunctions();
    [$cart] = $this->matomoParameters();
    $this->assertSame('1', $cart['consent']);
  }

  /**
   * Notes that a step of an order has been tracked.
   */
  protected function keyValueMark(OrderInterface $order, string $event): void {
    $this->container->get('keyvalue.expirable')->get('matomo_site_kit_commerce')->set($order->id() . ':' . $event, 1);
  }

}
