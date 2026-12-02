<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Kernel;

use Drupal\Component\Gettext\PoMemoryWriter;
use Drupal\Component\Gettext\PoStreamReader;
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
    $projects = ['matomo_site_kit' => ['info' => []]];
    $this->container->get('module_handler')->alter('locale_translation_projects', $projects);
    $pattern = $projects['matomo_site_kit']['info']['interface translation server pattern'];

    $sources = [];
    $languages = ['ar', 'de', 'es', 'fr', 'it', 'ja', 'nl', 'pl', 'pt-br', 'pt-pt', 'zh-hans', 'zh-hant'];
    foreach ($languages as $language) {
      $reader = new PoStreamReader();
      $reader->setLangcode($language);
      $reader->setURI($this->root . '/' . strtr($pattern, ['%project' => 'matomo_site_kit', '%language' => $language]));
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
   * Finds the placeholders and the HTML tags of a string, in any order.
   */
  protected function placeholders(string $string): array {
    preg_match_all('/<[^>]+>|\{\w+\}|(?<![a-zA-Z0-9.])[@%][a-z]+/', $string, $matches);
    sort($matches[0]);
    return $matches[0];
  }

}
