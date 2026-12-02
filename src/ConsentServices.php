<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Lists the choices that the cookie banner of the site offers.
 *
 * Knows EU Cookie Compliance, Klaro and COOKiES.
 */
class ConsentServices {

  /**
   * Setting that lets this class find the choice.
   */
  public const AUTO = 'auto';

  /**
   * What applies to Matomo: its own service, else the category of statistics.
   *
   * A banner without categories has one choice, its key ends with a colon.
   */
  protected const PATTERNS = [
    '/:matomo/',
    '/:.*(analytic|statisti|audience|performance|measurement)/',
    '/:$/',
  ];

  /**
   * Entity type of the choices, keyed by module.
   */
  protected const ENTITY_TYPES = [
    'eu_cookie_compliance' => 'cookie_category',
    'klaro' => 'klaro_app',
    'cookies' => 'cookies_service',
  ];

  public function __construct(
    protected ModuleHandlerInterface $moduleHandler,
    protected ModuleExtensionList $moduleList,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Finds the choice that applies to Matomo.
   *
   * @param string $setting
   *   The saved setting: a key of options(), "auto", or an empty string.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the choices.
   *
   * @return string
   *   A key of options(), or an empty string if none applies.
   */
  public function resolve(string $setting, CacheableMetadata $cacheability): string {
    if ($setting === '') {
      return '';
    }
    foreach (self::ENTITY_TYPES as $module => $entity_type) {
      if ($this->moduleHandler->moduleExists($module)) {
        $cacheability->addCacheTags(['config:' . $module . '.settings', 'config:' . $entity_type . '_list']);
      }
    }

    $options = $this->options();
    if ($setting !== self::AUTO) {
      return isset($options[$setting]) ? $setting : '';
    }
    foreach (self::PATTERNS as $pattern) {
      foreach ($options as $key => $label) {
        if (preg_match($pattern, $key)) {
          return $key;
        }
      }
    }
    return '';
  }

  /**
   * The available choices.
   *
   * @return array<string, string>
   *   Labels keyed by "module:choice". The choice is empty when visitors accept
   *   or refuse everything at once.
   */
  public function options(): array {
    $options = [];
    foreach (self::ENTITY_TYPES as $module => $entity_type) {
      if (!$this->moduleHandler->moduleExists($module)) {
        continue;
      }
      $name = $this->moduleList->getName($module);
      if ($module === 'eu_cookie_compliance' && $this->configFactory->get('eu_cookie_compliance.settings')->get('method') !== 'categories') {
        $options[$module . ':'] = $name;
        continue;
      }
      foreach ($this->entityTypeManager->getStorage($entity_type)->loadMultiple() as $id => $entity) {
        // Both Klaro and COOKiES come with services that are off.
        if ($entity instanceof ConfigEntityInterface && $entity->status()) {
          $options[$module . ':' . $id] = $name . ': ' . $entity->label();
        }
      }
    }
    return $options;
  }

}
