<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\language\ConfigurableLanguageInterface;
use Drupal\locale\Gettext;

/**
 * Translations that come with the module.
 *
 * The files in translations/ are a first seed: they are imported as
 * non-customized strings and never replace an existing translation, so the
 * translations from localize.drupal.org take over as soon as they exist.
 */
class TranslationHooks {

  /**
   * Constructs a TranslationHooks object.
   */
  public function __construct(
    protected ModuleExtensionList $moduleList,
    protected ModuleHandlerInterface $moduleHandler,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected string $root,
  ) {}

  /**
   * Implements hook_modules_installed().
   */
  #[Hook('modules_installed')]
  public function modulesInstalled(array $modules, bool $is_syncing = FALSE): void {
    if ($is_syncing || !array_intersect(['matomo_site_kit', 'locale'], $modules) || !$this->moduleHandler->moduleExists('language')) {
      return;
    }
    $langcodes = $this->entityTypeManager->getStorage('configurable_language')->getQuery()
      ->accessCheck(FALSE)
      ->condition('locked', FALSE)
      ->execute();
    $this->import(array_values($langcodes));
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for configurable_language.
   */
  #[Hook('configurable_language_insert')]
  public function configurableLanguageInsert(ConfigurableLanguageInterface $language): void {
    if (!$language->isSyncing() && !$language->isLocked()) {
      $this->import([$language->getId()]);
    }
  }

  /**
   * Imports the bundled file of each language, keeping existing strings.
   *
   * @param string[] $langcodes
   *   Language codes of the site.
   */
  public function import(array $langcodes): void {
    if (!$this->moduleHandler->moduleExists('locale')) {
      return;
    }
    $this->moduleHandler->loadInclude('locale', 'module');
    $imported = FALSE;
    foreach ($langcodes as $langcode) {
      $uri = $this->path($langcode);
      if (!is_file($uri)) {
        continue;
      }
      Gettext::fileToDatabase((object) ['uri' => $uri, 'langcode' => $langcode], [
        'customized' => LOCALE_NOT_CUSTOMIZED,
        'overwrite_options' => ['not_customized' => FALSE, 'customized' => FALSE],
      ]);
      $imported = TRUE;
    }
    if ($imported) {
      $this->cacheTagsInvalidator->invalidateTags(['locale']);
    }
  }

  /**
   * Path of the bundled translation file of a language.
   */
  public function path(string $langcode): string {
    return $this->root . '/' . $this->moduleList->getPath('matomo_site_kit') . '/translations/matomo_site_kit.' . $langcode . '.po';
  }

}
