<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\matomo_site_kit\Hook\PageHooks;
use Drupal\matomo_site_kit\SearchDetector;
use Drupal\matomo_site_kit\VisitorEvents;
use Drupal\node\Entity\Node;
use Drupal\search\Entity\SearchPage;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the site search tracking.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit\SearchDetector
 * @group matomo_site_kit
 */
#[CoversClass(SearchDetector::class)]
#[Group('matomo_site_kit')]
#[RunTestsInSeparateProcesses]
class SiteSearchTest extends MatomoSiteKitKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['views'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['views']);

    $this->createContentType(['type' => 'news']);
    foreach (['Tram line', 'Tram station', 'Library'] as $title) {
      Node::create(['type' => 'news', 'title' => $title])->save();
    }
  }

  /**
   * Installs core Search, which left Drupal in version 12.
   */
  protected function installCoreSearch(): void {
    $extensions = $this->container->get('extension.list.module');
    if (!$extensions->exists('search')) {
      $this->markTestSkipped('The Search module is not available.');
    }
    // Content search became a module of its own in Drupal 11.4.
    $this->enableModules(array_values(array_filter(['search', 'search_node'], $extensions->exists(...))));
    $this->installSchema('search', ['search_index', 'search_dataset', 'search_total']);
    $this->installConfig(['search']);
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('search content')->save();

    SearchPage::create([
      'id' => 'content',
      'plugin' => 'node_search',
      'path' => 'content',
      'label' => 'Content',
      'configuration' => ['rankings' => []],
    ])->save();
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.search')->createInstance('node_search')->updateIndex();
  }

  /**
   * Core Search reports the keyword and the number of results.
   */
  public function testCoreSearch(): void {
    $this->installCoreSearch();

    $this->assertSame('search', $this->pageContext('/search/content?keys=tram')['page_type']);
    $this->config('search.settings')->set('default_page', 'content')->save();
    $this->assertEquals([
      'search' => [
        'queue' => '_paq',
        'wait' => TRUE,
        'keyword' => 'tram',
        'category' => 'general',
      ],
      'searchCount' => 2,
      'forms' => '_mtm',
      'contact' => '_mtm',
      'events' => [
        'queue' => '_mtm',
        'definitions' => $this->container->get(VisitorEvents::class)->definitions(),
        'cookiePath' => '/',
      ],
    ], $this->drupalSettings('/search/content?keys=tram'));
    $this->configure(['site_search_target' => 'datalayer']);
    $this->assertSame('_mtm', $this->drupalSettings('/search/content?keys=tram')['search']['queue']);

    // No keyword, no search.
    $this->assertArrayNotHasKey('search', $this->drupalSettings('/search/content'));
    $this->assertArrayNotHasKey('search', $this->drupalSettings('/search/content?keys[]=tram'));
  }

  /**
   * A search without result is the one a site wants to know about.
   */
  public function testCoreSearchWithoutResult(): void {
    $this->installCoreSearch();
    $this->assertSame(0, $this->drupalSettings('/search/content?keys=airport')['searchCount']);
  }

  /**
   * A Views page with a full text filter is a search page.
   */
  public function testViewsSearch(): void {
    View::create([
      'id' => 'directory',
      'label' => 'Directory',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_plugin' => 'default',
          'display_options' => [
            'access' => ['type' => 'perm', 'options' => ['perm' => 'access content']],
            'pager' => ['type' => 'full', 'options' => ['items_per_page' => 1]],
            'row' => ['type' => 'fields'],
            'fields' => [
              'title' => [
                'id' => 'title',
                'table' => 'node_field_data',
                'field' => 'title',
                'entity_type' => 'node',
                'entity_field' => 'title',
                'plugin_id' => 'field',
              ],
            ],
            'filters' => [
              'combine' => [
                'id' => 'combine',
                'table' => 'views',
                'field' => 'combine',
                'plugin_id' => 'combine',
                'operator' => 'contains',
                'exposed' => TRUE,
                'expose' => ['operator_id' => 'combine_op', 'identifier' => 'q_text', 'label' => 'Search'],
                'fields' => ['title' => 'title'],
              ],
            ],
          ],
        ],
        'page_1' => [
          'id' => 'page_1',
          'display_plugin' => 'page',
          'display_options' => ['path' => 'directory'],
        ],
      ],
    ])->save();
    $this->container->get('router.builder')->rebuild();

    $context = $this->pageContext('/directory');
    $this->assertSame('view_directory', $context['page_type']);
    $this->assertSame('directory', $context['content_id']);
    $this->assertSame('/directory', $context['content_path']);
    $this->assertArrayNotHasKey('search', $this->drupalSettings('/directory'));

    $this->assertSame('search', $this->pageContext('/directory?q_text=tram')['page_type']);
    $settings = $this->drupalSettings('/directory?q_text=tram');
    $this->assertSame('tram', $settings['search']['keyword']);
    $this->assertSame('directory', $settings['search']['category']);
    // The total, not the number of rows on the page.
    $this->assertSame(2, $settings['searchCount']);

    // This pager counts nothing by itself.
    $view = View::load('directory');
    $display = &$view->getDisplay('default');
    $display['display_options']['pager']['type'] = 'mini';
    $view->save();
    $this->assertSame(2, $this->drupalSettings('/directory?q_text=tram')['searchCount']);

    $attachments = [];
    $route = $this->container->get('router.route_provider')->getRouteByName('view.directory.page_1');
    $request = Request::create('/directory');
    $request->attributes->add($route->getDefaults() + [
      '_route' => 'view.directory.page_1',
      '_route_object' => $route,
    ]);
    $this->container->get('request_stack')->push($request);
    $this->container->get(PageHooks::class)->pageAttachments($attachments);
    $this->container->get('request_stack')->pop();
    $this->assertContains('url.query_args:q_text', $attachments['#cache']['contexts']);
  }

  /**
   * In the classic code, the search replaces the page view.
   */
  public function testClassic(): void {
    $this->installCoreSearch();

    $this->configure(['method' => 'classic']);
    $this->assertStringNotContainsString('trackPageView', $this->snippet('/search/content?keys=tram'));
    $search = $this->drupalSettings('/search/content?keys=tram')['search'];
    $this->assertSame('_paq', $search['queue']);
    $this->assertFalse($search['wait']);

    $this->configure(['method' => 'classic', 'site_search' => FALSE]);
    $this->assertStringContainsString('trackPageView', $this->snippet('/search/content?keys=tram'));
    $this->assertArrayNotHasKey('search', $this->drupalSettings('/search/content?keys=tram'));
  }

}
