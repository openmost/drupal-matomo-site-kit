<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\user\UserInterface;

/**
 * Gathers what every tracking method sends about the current page.
 */
class PageData {

  public function __construct(
    protected TrackingSettings $settings,
    protected PageContextBuilder $contextBuilder,
    protected SearchDetector $searchDetector,
    protected AccountInterface $currentUser,
    protected PrivateKey $privateKey,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Category of the current search.
   */
  public function searchCategory(): string {
    return $this->searchDetector->getCategory();
  }

  /**
   * Describes the page.
   *
   * @param int|null $error_status
   *   The HTTP status of an error page.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the values.
   *
   * @return array{context: array<string, scalar>, search: ?string}
   *   The page context, and the keyword when site search is on.
   */
  public function collect(?int $error_status, CacheableMetadata $cacheability): array {
    $keyword = $error_status ? '' : $this->searchDetector->getKeyword();
    $context = $this->contextBuilder->build($this->currentUser, $keyword !== '', $error_status, $cacheability);

    if ($this->settings->get('user_id') && $this->currentUser->isAuthenticated()) {
      $roles = $this->currentUser->getRoles(TRUE);
      $context['user_role'] = $roles ? implode(', ', $roles) : AccountInterface::AUTHENTICATED_ROLE;
    }

    return [
      'context' => $context,
      'search' => $keyword !== '' && $this->settings->get('site_search') ? $keyword : NULL,
    ];
  }

  /**
   * User-provided data, in the format of Google Ads enhanced conversions.
   *
   * The email address is all that Drupal knows. Sites that ask for more can add
   * it with hook_matomo_site_kit_user_data_alter(). Like the User ID, it must
   * stay out of shared caches.
   */
  public function userData(): array {
    if (!$this->settings->get('user_data') || !$this->currentUser->isAuthenticated()) {
      return [];
    }
    $user = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
    if (!$user instanceof UserInterface) {
      return [];
    }

    $data = [];
    if ($email = trim((string) $user->getEmail())) {
      $data['sha256_email_address'] = self::hashEmail($email);
    }
    $this->moduleHandler->alter('matomo_site_kit_user_data', $data, $user);
    return $data;
  }

  /**
   * Hashes an email address the way Google Ads expects it.
   */
  public static function hashEmail(string $email): string {
    $email = mb_strtolower(trim($email));
    // Google ignores the dots of its own addresses and expects the same here.
    if (preg_match('/^(.+)@(gmail|googlemail)\.com$/', $email, $matches)) {
      $email = str_replace('.', '', $matches[1]) . '@' . $matches[2] . '.com';
    }
    return hash('sha256', $email);
  }

  /**
   * The product or the product category that the page shows.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the values.
   *
   * @return array{sku?: string, name?: string, categories?: string[], price?: float}
   *   The values, an empty array on other pages.
   */
  public function ecommerceView(CacheableMetadata $cacheability): array {
    $view = [];
    $this->moduleHandler->alter('matomo_site_kit_ecommerce_view', $view, $cacheability);
    return $view;
  }

  /**
   * Values of the configured custom dimensions.
   *
   * @return array<int, scalar>
   *   Values keyed by dimension ID.
   */
  public function customDimensions(array $context): array {
    $dimensions = [];
    foreach ($this->settings->get('custom_dimensions') ?? [] as $id => $key) {
      if (isset($context[$key]) && $context[$key] !== '') {
        $dimensions[$id] = $context[$key];
      }
    }
    return $dimensions;
  }

  /**
   * Pseudonymous identifier of the authenticated user.
   *
   * Same hash as the Matomo Analytics module, so that a site which moves from
   * it keeps its User IDs.
   *
   * This and the user-provided data differ for each user. They must stay out of
   * the page that the dynamic page cache shares between users.
   */
  public function userId(): ?string {
    if (!$this->settings->get('user_id') || !$this->currentUser->isAuthenticated()) {
      return NULL;
    }
    return Crypt::hmacBase64((string) $this->currentUser->id(), $this->privateKey->get() . Settings::getHashSalt());
  }

}
