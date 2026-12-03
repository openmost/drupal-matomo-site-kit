<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Utility\Html;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Describes the current page for the dataLayer.
 *
 * Keys are flat and stable, they end up as Tag Manager variables. page_type is
 * the template or the main object of the page, the content_* keys tell which
 * one it is. page_type and content_type are the same in every language. Values
 * never hold personal data.
 */
class PageContextBuilder {

  use StringTranslationTrait;

  /**
   * Page types of routes that display neither a content entity nor a view.
   */
  protected const ROUTE_PAGE_TYPES = [
    'user.login' => 'user_login',
    'user.register' => 'user_register',
    'user.pass' => 'user_password',
    'contact.site_page' => 'contact',
    'entity.contact_form.canonical' => 'contact',
    'entity.webform.canonical' => 'webform',
  ];

  /**
   * End of the path of legal pages, whatever their content type.
   */
  protected const LEGAL_PATHS = [
    // English.
    'accessibility-statement', 'cookie-policy', 'cookies', 'legal',
    'legal-notice', 'privacy', 'privacy-policy', 'terms', 'terms-and-conditions',
    'terms-of-service', 'terms-of-use',
    // French.
    'accessibilite', 'cgu', 'cgv', 'conditions-generales',
    'conditions-generales-dutilisation', 'conditions-generales-de-vente',
    'confidentialite', 'declaration-daccessibilite', 'donnees-personnelles',
    'mentions-legales', 'politique-de-confidentialite', 'politique-de-cookies',
    // German, Spanish, Italian, Dutch, Portuguese.
    'agb', 'datenschutz', 'datenschutzerklaerung', 'impressum',
    'aviso-legal', 'politica-de-privacidad', 'note-legali', 'privacybeleid',
    'politica-de-privacidade',
  ];

  public function __construct(
    protected RouteMatchInterface $routeMatch,
    protected PathMatcherInterface $pathMatcher,
    protected LanguageManagerInterface $languageManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityRepositoryInterface $entityRepository,
    protected ModuleHandlerInterface $moduleHandler,
    protected TitleResolverInterface $titleResolver,
    protected RequestStack $requestStack,
  ) {}

  /**
   * Lists the keys a page context may hold.
   *
   * @return array<string, string>
   *   Labels keyed by dataLayer key.
   */
  public function keys(): array {
    $keys = [
      'page_type' => (string) $this->t('Page type'),
      'content_type' => (string) $this->t('Content type'),
      'content_id' => (string) $this->t('Content ID'),
      'content_title' => (string) $this->t('Content title'),
      'content_path' => (string) $this->t('Content path'),
      'content_published' => (string) $this->t('Publication date'),
      'content_updated' => (string) $this->t('Update date'),
      'vocabulary' => (string) $this->t('Vocabulary of a term page'),
      'term_parent' => (string) $this->t('Parent of a term page'),
      'locale' => (string) $this->t('Language'),
      'user_login_status' => (string) $this->t('Login status'),
      'user_role' => (string) $this->t('Roles, when User ID is on'),
    ];
    if ($this->entityTypeManager->hasDefinition('taxonomy_vocabulary')) {
      foreach ($this->entityTypeManager->getStorage('taxonomy_vocabulary')->loadMultiple() as $id => $vocabulary) {
        $keys += [$id => (string) $this->t('Vocabulary: @label', ['@label' => $vocabulary->label()])];
      }
    }
    $this->moduleHandler->alter('matomo_site_kit_page_context_keys', $keys);
    return $keys;
  }

  /**
   * Builds the page context.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user.
   * @param bool $is_search
   *   Whether the page shows search results.
   * @param int|null $error_status
   *   The HTTP status of an error page.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the values.
   *
   * @return array<string, scalar>
   *   The context, keyed by dataLayer key.
   */
  public function build(AccountInterface $account, bool $is_search, ?int $error_status, CacheableMetadata $cacheability): array {
    $cacheability->addCacheContexts([
      'route',
      'url.path',
      'user.roles:authenticated',
      'languages:' . LanguageInterface::TYPE_CONTENT,
    ]);

    $context = [
      'page_type' => 'other',
      'locale' => $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)->getId(),
      'user_login_status' => $account->isAuthenticated() ? 'logged_in' : 'logged_out',
    ];

    if ($error_status) {
      $context['page_type'] = 'error_' . $error_status;
      $context['content_path'] = $this->currentPath($cacheability);
    }
    else {
      $context = array_merge($context, $this->describeRoute($cacheability));
      if ($is_search) {
        $context['page_type'] = 'search';
      }
      elseif ($this->pathMatcher->isFrontPage()) {
        $context['page_type'] = 'home';
      }
    }

    $this->moduleHandler->alter('matomo_site_kit_page_context', $context, $cacheability);

    return $context;
  }

  /**
   * Describes the page from its route.
   */
  protected function describeRoute(CacheableMetadata $cacheability): array {
    $route_name = (string) $this->routeMatch->getRouteName();

    if (preg_match('/^entity\.(\w+)\.canonical$/', $route_name, $matches)) {
      $entity = $this->routeMatch->getParameter($matches[1]);
      if ($entity instanceof ContentEntityInterface) {
        return $this->describeEntity($entity, $cacheability);
      }
    }

    $context = [];
    $view_id = $this->routeMatch->getParameter('view_id');
    if (isset(self::ROUTE_PAGE_TYPES[$route_name])) {
      $context['page_type'] = self::ROUTE_PAGE_TYPES[$route_name];
      $form = $this->routeMatch->getParameter('webform') ?? $this->routeMatch->getParameter('contact_form');
      if ($form instanceof ConfigEntityInterface) {
        $cacheability->addCacheableDependency($form);
        $context['content_type'] = $this->entityTypeLabel($form);
        $context['content_id'] = (string) $form->id();
      }
    }
    elseif ($view_id && str_starts_with($route_name, 'view.')) {
      $context = [
        'page_type' => 'view_' . $view_id,
        'content_type' => 'View',
        'content_id' => $view_id,
      ];
    }

    $title = $this->routeTitle();
    return $context + ($title === '' ? [] : ['content_title' => $title]) + ['content_path' => $this->currentPath($cacheability)];
  }

  /**
   * Title of a page that is not a content entity.
   */
  protected function routeTitle(): string {
    $request = $this->requestStack->getCurrentRequest();
    $route = $this->routeMatch->getRouteObject();
    // Routes about a user may have the name of that user as title.
    if (!$request || !$route || $this->routeMatch->getParameter('user')) {
      return '';
    }
    $title = $this->titleResolver->getTitle($request, $route);
    if (is_array($title)) {
      $title = $title['#markup'] ?? $title['#plain_text'] ?? '';
    }
    return trim(Html::decodeEntities(strip_tags((string) $title)));
  }

  /**
   * Path of the current page, without its query string.
   */
  protected function currentPath(CacheableMetadata $cacheability): string {
    $cacheability->addCacheContexts(['url.path']);
    $request = $this->requestStack->getCurrentRequest();
    return $request ? mb_scrub($request->getBaseUrl() . $request->getPathInfo()) : '';
  }

  /**
   * Describes a content entity.
   */
  protected function describeEntity(ContentEntityInterface $entity, CacheableMetadata $cacheability): array {
    $entity = $this->entityRepository->getTranslationFromContext($entity);
    $cacheability->addCacheableDependency($entity);

    // The name of the user, also found in the title and the path, is personal
    // data.
    if ($entity instanceof UserInterface) {
      return [
        'page_type' => 'user_profile',
        'content_type' => $this->entityTypeLabel($entity),
        'content_id' => (int) $entity->id(),
      ];
    }

    if ($entity instanceof TermInterface) {
      $context = [
        'page_type' => 'taxonomy_' . $entity->bundle(),
        'content_type' => $this->bundleLabel($entity, $cacheability),
        'content_id' => (int) $entity->id(),
      ] + $this->describeAddress($entity, $cacheability) + [
        'content_updated' => gmdate('Y-m-d', (int) $entity->getChangedTime()),
        'vocabulary' => $entity->bundle(),
      ];
      if ($parent = $this->parentName($entity, $cacheability)) {
        $context['term_parent'] = $parent;
      }
      // Same key as on the contents that carry the term.
      return $context + [$entity->bundle() => (string) $entity->label()];
    }

    $context = [
      'page_type' => $entity->bundle(),
      'content_type' => $this->bundleLabel($entity, $cacheability),
      'content_id' => is_numeric($entity->id()) ? (int) $entity->id() : (string) $entity->id(),
    ] + $this->describeAddress($entity, $cacheability);
    if ($entity instanceof NodeInterface) {
      $context['content_published'] = gmdate('Y-m-d', (int) $entity->getCreatedTime());
    }
    if ($entity instanceof EntityChangedInterface) {
      $context['content_updated'] = gmdate('Y-m-d', (int) $entity->getChangedTime());
    }

    if (in_array(basename($context['content_path']), self::LEGAL_PATHS, TRUE)) {
      $context['page_type'] = 'legal';
    }

    // A vocabulary named like a key above must not replace it.
    return $context + $this->describeTerms($entity, $cacheability);
  }

  /**
   * Name of the parent of a term, empty at the top of the vocabulary.
   */
  protected function parentName(TermInterface $term, CacheableMetadata $cacheability): string {
    $parent = $term->get('parent')->entity;
    if (!$parent instanceof TermInterface) {
      return '';
    }
    $parent = $this->entityRepository->getTranslationFromContext($parent);
    $access = $parent->access('view', NULL, TRUE);
    $cacheability->addCacheableDependency($parent);
    $cacheability->addCacheableDependency($access);
    return $access->isAllowed() ? (string) $parent->label() : '';
  }

  /**
   * Title and path of an entity, the path is the same with any query string.
   */
  protected function describeAddress(ContentEntityInterface $entity, CacheableMetadata $cacheability): array {
    $url = $entity->toUrl()->toString(TRUE);
    $cacheability->addCacheableDependency($url);
    return [
      'content_title' => (string) $entity->label(),
      'content_path' => $url->getGeneratedUrl(),
    ];
  }

  /**
   * Lists the terms of an entity, one key per vocabulary.
   *
   * @return array<string, string>
   *   Comma separated term names, keyed by vocabulary ID.
   */
  protected function describeTerms(ContentEntityInterface $entity, CacheableMetadata $cacheability): array {
    $names = [];

    foreach ($entity->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() !== 'entity_reference' || $definition->getSetting('target_type') !== 'taxonomy_term') {
        continue;
      }

      $items = $entity->get($field_name);
      $access = $items->access('view', NULL, TRUE);
      $cacheability->addCacheableDependency($access);
      if (!$access->isAllowed() || !$items instanceof EntityReferenceFieldItemListInterface) {
        continue;
      }

      foreach ($items->referencedEntities() as $term) {
        $term = $this->entityRepository->getTranslationFromContext($term);
        $access = $term->access('view', NULL, TRUE);
        $cacheability->addCacheableDependency($term);
        $cacheability->addCacheableDependency($access);
        if ($access->isAllowed()) {
          $names[$term->bundle()][$term->id()] = (string) $term->label();
        }
      }
    }

    return array_map(static fn (array $labels): string => implode(', ', $labels), $names);
  }

  /**
   * Original label of the bundle, page_type already holds its machine name.
   */
  protected function bundleLabel(ContentEntityInterface $entity, CacheableMetadata $cacheability): string {
    $bundle_entity_type = $entity->getEntityType()->getBundleEntityType();
    $storage = $bundle_entity_type ? $this->entityTypeManager->getStorage($bundle_entity_type) : NULL;
    $bundle = $storage instanceof ConfigEntityStorageInterface ? $storage->loadOverrideFree($entity->bundle()) : NULL;
    if (!$bundle) {
      return $this->entityTypeLabel($entity);
    }
    $cacheability->addCacheableDependency($bundle);
    return (string) $bundle->label();
  }

  /**
   * Label of an entity type, without the translation of the current language.
   */
  protected function entityTypeLabel(EntityInterface $entity): string {
    $label = $entity->getEntityType()->getLabel();
    return $label instanceof TranslatableMarkup ? $label->getUntranslatedString() : (string) $label;
  }

}
