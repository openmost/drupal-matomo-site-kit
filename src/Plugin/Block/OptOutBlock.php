<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Plugin\Block;

use Drupal\Component\Utility\Html;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\matomo_site_kit\TrackingSettings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets visitors object to the tracking.
 */
#[Block(
  id: 'matomo_site_kit_opt_out',
  admin_label: new TranslatableMarkup('Matomo opt-out'),
  category: new TranslatableMarkup('Matomo'),
)]
class OptOutBlock extends BlockBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected TrackingSettings $settings,
    protected LanguageManagerInterface $languageManager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(TrackingSettings::class),
      $container->get('language_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return ['show_intro' => TRUE];
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form['show_intro'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the introduction text'),
      '#default_value' => $this->configuration['show_intro'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    $this->configuration['show_intro'] = (bool) $form_state->getValue('show_intro');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $build = [];
    $cacheability = (new CacheableMetadata())
      ->addCacheableDependency($this->settings->config())
      ->addCacheContexts(['languages:' . LanguageInterface::TYPE_INTERFACE]);

    if ($this->settings->host() !== '') {
      $id = Html::getUniqueId('matomo-opt-out');
      $build['container'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['id' => $id],
      ];
      $build['script'] = [
        '#type' => 'html_tag',
        '#tag' => 'script',
        '#attributes' => [
          'src' => Url::fromUri($this->settings->host() . '/index.php', [
            'query' => [
              'module' => 'CoreAdminHome',
              'action' => 'optOutJS',
              'divId' => $id,
              'language' => $this->languageManager->getCurrentLanguage()->getId(),
              'showIntro' => (int) $this->configuration['show_intro'],
              // Without script there is no tracker to wait for.
            ] + ($this->settings->usesServer() ? ['useCookiesTimeout' => 0] : []),
          ])->toString(),
          'defer' => TRUE,
        ],
      ];
      // Tells CspSubscriber to allow this script.
      $build['#attached']['drupalSettings']['matomoSiteKit']['optOut'] = TRUE;
    }

    $cacheability->applyTo($build);
    return $build;
  }

}
