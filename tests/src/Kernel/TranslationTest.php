<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\Component\Gettext\PoMemoryWriter;
use Drupal\Component\Gettext\PoStreamReader;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\matomo_site_kit\Hook\TranslationHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the translations that come with the module.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit\Hook\TranslationHooks
 * @group matomo_site_kit
 */
#[CoversClass(TranslationHooks::class)]
#[Group('matomo_site_kit')]
#[RunTestsInSeparateProcesses]
class TranslationTest extends MatomoSiteKitKernelTestBase {

  /**
   * Every language has the same strings, with their placeholders.
   */
  public function testTranslations(): void {
    $hooks = $this->container->get(TranslationHooks::class);

    $sources = [];
    $languages = ['ar', 'de', 'es', 'fr', 'it', 'ja', 'nl', 'pl', 'pt-br', 'pt-pt', 'zh-hans', 'zh-hant'];
    foreach ($languages as $language) {
      $reader = new PoStreamReader();
      $reader->setLangcode($language);
      $reader->setURI($hooks->path($language));
      $reader->open();
      $writer = new PoMemoryWriter();
      $writer->writeItems($reader);
      $translations = $writer->getData()[''];
      foreach ($translations as $source => $translation) {
        $this->assertNotSame('', $translation, "$language: $source");
        $this->assertSame($this->placeholders($source), $this->placeholders($translation), "$language: $source");
      }
      $strings = array_keys($translations);
      $sources[$language] = $strings;
      $this->assertNotEmpty($strings);
      $this->assertSame($sources['ar'], $strings, $language);
    }
  }

  /**
   * The bundled files seed a new language and never replace a translation.
   */
  public function testSeed(): void {
    $this->enableModules(['language', 'locale']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['language', 'locale']);

    $projects = ['matomo_site_kit' => ['info' => []]];
    $this->container->get('module_handler')->alter('locale_translation_projects', $projects);
    $this->assertArrayNotHasKey('interface translation server pattern', $projects['matomo_site_kit']['info'], 'localize.drupal.org stays the source.');

    ConfigurableLanguage::createFromLangcode('fr')->save();
    $storage = $this->container->get('locale.storage');
    $this->assertSame('URL de Matomo', $storage->findTranslation(['source' => 'Matomo URL', 'language' => 'fr'])->getString());

    $storage->findTranslation(['source' => 'Matomo URL', 'language' => 'fr'])->setString('Adresse de Matomo')->save();
    $this->container->get(TranslationHooks::class)->import(['fr']);
    $this->assertSame('Adresse de Matomo', $storage->findTranslation(['source' => 'Matomo URL', 'language' => 'fr'])->getString());
  }

  /**
   * Finds the placeholders and the HTML tags of a string, in any order.
   */
  protected function placeholders(string $string): array {
    preg_match_all('/<[^>]+>|\{\w+\}|(?<![a-zA-Z0-9.])[@%][a-z]+/', $string, $matches);
    sort($matches[0]);
    return $matches[0];
  }

}
