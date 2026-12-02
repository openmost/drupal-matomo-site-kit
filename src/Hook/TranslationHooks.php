<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Translations that come with the module.
 */
class TranslationHooks {

  /**
   * Constructs a TranslationHooks object.
   */
  public function __construct(
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_locale_translation_projects_alter().
   */
  #[Hook('locale_translation_projects_alter')]
  public function localeTranslationProjectsAlter(array &$projects): void {
    if (isset($projects['matomo_site_kit'])) {
      $projects['matomo_site_kit']['info']['interface translation server pattern'] = $this->moduleList->getPath('matomo_site_kit') . '/translations/%project.%language.po';
    }
  }

}
