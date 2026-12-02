<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\path_alias\AliasManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Decides which pages and which users are tracked.
 */
class TrackingPolicy {

  /**
   * Paths that hold a credential, after any language prefix.
   */
  protected const SECRET_PATHS = '#/user/(?:reset|\d+/cancel/confirm)/#';

  public function __construct(
    protected RouteMatchInterface $routeMatch,
    protected RequestStack $requestStack,
    protected AdminContext $adminContext,
    protected PathMatcherInterface $pathMatcher,
    protected CurrentPathStack $currentPath,
    protected AliasManagerInterface $aliasManager,
  ) {}

  /**
   * Whether the current page may load anything from this module.
   *
   * @param string[] $excluded_paths
   *   Path patterns, matched on the alias and on the system path.
   */
  public function isPageTrackable(array $excluded_paths): bool {
    if ($this->urlHoldsSecret()) {
      return FALSE;
    }
    // An error page has its own route, at the address of the page it replaces.
    foreach ([$this->routeMatch, $this->requestedRoute()] as $route_match) {
      $route = $route_match->getRouteObject();
      if ($this->adminContext->isAdminRoute($route) || $route?->getOption('_layout_builder') || $route_match->getRouteName() === 'entity.node.preview') {
        return FALSE;
      }
    }
    if (!$excluded_paths) {
      return TRUE;
    }

    $path = $this->currentPath->getPath($this->requestStack->getCurrentRequest());
    $path = $path === '/' ? $path : rtrim($path, '/');
    $alias = mb_strtolower($this->aliasManager->getAliasByPath($path));
    $patterns = mb_strtolower(implode("\n", $excluded_paths));

    return !$this->pathMatcher->matchPath($alias, $patterns)
      && !$this->pathMatcher->matchPath(mb_strtolower($path), $patterns);
  }

  /**
   * Whether the user has none of the excluded roles.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user.
   * @param string[] $excluded_roles
   *   Role IDs.
   */
  public function isUserTrackable(AccountInterface $account, array $excluded_roles): bool {
    return !array_intersect($account->getRoles(), $excluded_roles);
  }

  /**
   * One-time login links and password forms carry credentials in their URL.
   *
   * Matomo records the page URL, so those pages must never be tracked.
   */
  protected function urlHoldsSecret(): bool {
    $request = $this->requestStack->getCurrentRequest();

    return preg_match(self::SECRET_PATHS, rawurldecode($request->getPathInfo())) === 1
      || $request->query->has('pass-reset-token')
      || ($this->requestedRoute()->getRouteName() === 'user.pass' && $request->query->has('name'));
  }

  /**
   * The route of the address, even when an error page replaces the page.
   */
  protected function requestedRoute(): RouteMatchInterface {
    return RouteMatch::createFromRequest($this->requestStack->getMainRequest());
  }

}
