<?php

declare(strict_types=1);

namespace Drupal\Tests\matomo_site_kit\Unit;

use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the settings helpers.
 *
 * @coversDefaultClass \Drupal\matomo_site_kit\TrackingSettings
 * @group matomo_site_kit
 */
#[CoversClass(TrackingSettings::class)]
#[Group('matomo_site_kit')]
class TrackingSettingsTest extends UnitTestCase {

  /**
   * Anything users paste becomes the base URL of the instance.
   *
   * @dataProvider hostProvider
   */
  #[DataProvider('hostProvider')]
  public function testNormalizeHost(string $value, string $expected): void {
    $this->assertSame($expected, TrackingSettings::normalizeHost($value));
  }

  /**
   * Data provider for testNormalizeHost().
   */
  public static function hostProvider(): array {
    return [
      'empty' => ['  ', ''],
      'base URL' => ['https://matomo.example.com', 'https://matomo.example.com'],
      'trailing slash' => ['https://matomo.example.com/', 'https://matomo.example.com'],
      'no scheme' => ['matomo.example.com', 'https://matomo.example.com'],
      'plain HTTP is kept' => ['http://matomo.example.com', 'http://matomo.example.com'],
      'subdirectory' => ['https://example.com/matomo/', 'https://example.com/matomo'],
      'copied from the address bar' => [
        'https://example.com/matomo/index.php?module=CoreHome&idSite=1#?period=day',
        'https://example.com/matomo',
      ],
      'tracker' => ['https://example.com/matomo.php', 'https://example.com'],
      'container' => ['https://example.com/js/container_abcd1234.js', 'https://example.com'],
      'cloud CDN' => [
        'https://cdn.matomo.cloud/acme.matomo.cloud/container_abcd1234.js',
        'https://acme.matomo.cloud',
      ],
      'cloud CDN, custom domain' => [
        'https://cdn.matomo.cloud/stats.example.com/container_abcd1234.js',
        'https://stats.example.com',
      ],
      'innocraft.cloud, plain HTTP' => ['http://acme.innocraft.cloud', 'https://acme.innocraft.cloud'],
      'innocraft.cloud, old CDN' => [
        'https://cdn.innocraft.cloud/acme.innocraft.cloud/container_abcd1234.js',
        'https://acme.innocraft.cloud',
      ],
      'cloud, plain HTTP' => ['http://acme.matomo.cloud/', 'https://acme.matomo.cloud'],
    ];
  }

  /**
   * The container ID is found in an ID, a URL or an embed code.
   *
   * @dataProvider containerProvider
   */
  #[DataProvider('containerProvider')]
  public function testNormalizeContainerId(string $value, string $expected): void {
    $this->assertSame($expected, TrackingSettings::normalizeContainerId($value));
  }

  /**
   * Data provider for testNormalizeContainerId().
   */
  public static function containerProvider(): array {
    return [
      'ID' => [' abcd1234 ', 'abcd1234'],
      'URL' => ['https://example.com/js/container_abcd1234.js', 'abcd1234'],
      'staging' => [
        'https://example.com/js/container_abcd1234_staging_0123456789abcdef.js',
        'abcd1234_staging_0123456789abcdef',
      ],
      'embed code' => [
        "<script>g.async=true; g.src='https://example.com/js/container_abcd1234.js';</script>",
        'abcd1234',
      ],
      'anything else is left to the validation' => ['<script>', '<script>'],
    ];
  }

  /**
   * Matomo Cloud serves its scripts from a CDN with another layout.
   *
   * @dataProvider scriptProvider
   */
  #[DataProvider('scriptProvider')]
  public function testBuildScriptUrl(string $host, ?string $container_id, string $expected): void {
    $this->assertSame($expected, TrackingSettings::buildScriptUrl($host, $container_id));
  }

  /**
   * Data provider for testBuildScriptUrl().
   */
  public static function scriptProvider(): array {
    return [
      ['https://example.com/matomo', NULL, 'https://example.com/matomo/matomo.js'],
      ['https://example.com/matomo', 'abcd1234', 'https://example.com/matomo/js/container_abcd1234.js'],
      ['https://acme.innocraft.cloud', NULL, 'https://cdn.matomo.cloud/acme.innocraft.cloud/matomo.js'],
      [
        'https://acme.innocraft.cloud',
        'abcd1234',
        'https://cdn.matomo.cloud/acme.innocraft.cloud/container_abcd1234.js',
      ],
      ['https://acme.matomo.cloud', NULL, 'https://cdn.matomo.cloud/acme.matomo.cloud/matomo.js'],
      [
        'https://acme.matomo.cloud',
        'abcd1234',
        'https://cdn.matomo.cloud/acme.matomo.cloud/container_abcd1234.js',
      ],
    ];
  }

}
