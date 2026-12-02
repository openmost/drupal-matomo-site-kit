<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Finds the searched keyword on core Search and on Views search pages.
 */
class SearchDetector {

  /**
   * Views filters that search text, Search API included.
   */
  protected const VIEWS_FILTERS = ['search_api_fulltext', 'search_keywords', 'combine'];

  /**
   * Category of the main search engine.
   */
  protected const GENERAL = 'general';

  public function __construct(
    protected RouteMatchInterface $routeMatch,
    protected RequestStack $requestStack,
    protected ModuleHandlerInterface $moduleHandler,
    protected PagerManagerInterface $pagerManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * The keyword searched on the current page, an empty string if none.
   */
  public function getKeyword(): string {
    $route_name = (string) $this->routeMatch->getRouteName();

    if (str_starts_with($route_name, 'search.view')) {
      return $this->queryValue('keys');
    }

    if (str_starts_with($route_name, 'view.') && $this->moduleHandler->moduleExists('views')) {
      foreach ($this->viewsIdentifiers() as $identifier) {
        $keyword = $this->queryValue($identifier);
        if ($keyword !== '') {
          return $keyword;
        }
      }
    }

    return '';
  }

  /**
   * Cache contexts of the keyword, other query strings do not matter.
   *
   * @return string[]
   *   The cache contexts.
   */
  public function getCacheContexts(): array {
    $route_name = (string) $this->routeMatch->getRouteName();
    $names = [];
    if (str_starts_with($route_name, 'search.view')) {
      $names = ['keys'];
    }
    elseif (str_starts_with($route_name, 'view.') && $this->moduleHandler->moduleExists('views')) {
      $names = $this->viewsIdentifiers();
    }
    return array_map(static fn (string $name): string => 'url.query_args:' . $name, array_values($names));
  }

  /**
   * Category of the current search.
   *
   * The main search engine of the site is "general". The others, such as a
   * directory or the search of users, have the name of their page or view.
   */
  public function getCategory(): string {
    $route_name = (string) $this->routeMatch->getRouteName();
    if (str_starts_with($route_name, 'search.view_')) {
      $page = substr($route_name, strlen('search.view_'));
      return $page === $this->configFactory->get('search.settings')->get('default_page') ? self::GENERAL : $page;
    }
    $view_id = (string) $this->routeMatch->getParameter('view_id');
    $path = (string) $this->routeMatch->getRouteObject()?->getPath();
    return $view_id === '' || preg_match('/search|recherche|suche|busqueda|ricerca|zoeken|busca/i', $view_id . $path) ? self::GENERAL : $view_id;
  }

  /**
   * Number of results of core Search, which always uses the default pager.
   *
   * A search without result creates no pager.
   *
   * The count of a view is attached to the view itself, so that it survives
   * when the rendered view comes from the cache.
   */
  public function getCoreSearchCount(): ?int {
    if (!str_starts_with((string) $this->routeMatch->getRouteName(), 'search.view') || $this->getKeyword() === '') {
      return NULL;
    }
    return (int) $this->pagerManager->getPager()?->getTotalItems();
  }

  /**
   * Whether a view is the one the current route displays.
   */
  public function isPageView(ViewExecutable $view): bool {
    return $this->routeMatch->getRouteName() === 'view.' . $view->id() . '.' . $view->current_display;
  }

  /**
   * Query string names of the search filters of the current views page.
   *
   * @return string[]
   *   The exposed filter identifiers.
   */
  protected function viewsIdentifiers(): array {
    $view = Views::getView((string) $this->routeMatch->getParameter('view_id'));
    if (!$view || !$view->setDisplay($this->routeMatch->getParameter('display_id'))) {
      return [];
    }

    $identifiers = [];
    foreach ($view->getDisplay()->getOption('filters') as $filter) {
      if (!empty($filter['exposed']) && in_array($filter['plugin_id'] ?? '', self::VIEWS_FILTERS, TRUE)) {
        $identifiers[] = $filter['expose']['identifier'] ?? '';
      }
    }
    return array_filter($identifiers);
  }

  /**
   * Reads a string from the query, ignoring arrays.
   */
  protected function queryValue(string $name): string {
    $value = $this->requestStack->getCurrentRequest()->query->all()[$name] ?? '';
    return is_string($value) ? mb_substr(trim(mb_scrub($value)), 0, 255) : '';
  }

}
