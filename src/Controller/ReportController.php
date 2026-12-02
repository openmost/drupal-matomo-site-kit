<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\matomo_site_kit\ReportBuilder;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Shows Matomo figures in the administration.
 */
class ReportController extends ControllerBase {

  public function __construct(protected ReportBuilder $reportBuilder) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get(ReportBuilder::class));
  }

  /**
   * Audience of the whole site.
   */
  public function overview(Request $request): array {
    $days = $this->days($request);
    return [
      'header' => $this->header($days, 'matomo_site_kit.report'),
      'report' => ReportBuilder::placeholder('site', [$days]),
      '#attached' => ['library' => ['matomo_site_kit/report', 'matomo_site_kit/chart']],
      '#cache' => ['contexts' => ['url.query_args:days'], 'tags' => ['config:matomo_site_kit.settings']],
    ];
  }

  /**
   * Audience of one content.
   */
  public function node(NodeInterface $node, Request $request): array {
    $days = $this->days($request);
    return [
      'header' => $this->header($days, 'matomo_site_kit.node_report', ['node' => $node->id()]),
      'report' => ReportBuilder::placeholder('url', [$node->toUrl('canonical', ['absolute' => TRUE])->toString(), $days]),
      '#attached' => ['library' => ['matomo_site_kit/report', 'matomo_site_kit/chart']],
      '#cache' => ['contexts' => ['url.query_args:days', 'url.site'], 'tags' => ['config:matomo_site_kit.settings']],
    ];
  }

  /**
   * Title of the tab of a content.
   */
  public function nodeTitle(NodeInterface $node): TranslatableMarkup {
    return $this->t('Statistics of %title', ['%title' => $node->label()]);
  }

  /**
   * Length of the period asked in the URL.
   */
  protected function days(Request $request): int {
    $days = (int) ($request->query->all()['days'] ?? 0);
    return in_array($days, ReportBuilder::PERIODS, TRUE) ? $days : ReportBuilder::DEFAULT_PERIOD;
  }

  /**
   * Links to the other periods and to Matomo.
   */
  protected function header(int $current, string $route_name, array $parameters = []): array {
    $matomo_url = $this->reportBuilder->matomoUrl($current);
    if (!$matomo_url) {
      return ['#cache' => ['max-age' => 0]];
    }

    $header = [
      '#type' => 'container',
      '#cache' => ['max-age' => 0],
      '#attributes' => ['class' => ['matomo-site-kit-header']],
    ];
    foreach (ReportBuilder::PERIODS as $days) {
      $header[$days] = [
        '#type' => 'link',
        '#title' => $this->t('Last @days days', ['@days' => $days]),
        '#url' => Url::fromRoute($route_name, $parameters, ['query' => ['days' => $days]]),
        '#attributes' => [
          'class' => array_merge(['button', 'button--small'], $days === $current ? ['button--primary'] : []),
        ] + ($days === $current ? ['aria-current' => 'true'] : []),
      ];
    }
    $header['matomo'] = [
      '#type' => 'link',
      '#title' => $this->t('Open Matomo'),
      '#url' => $matomo_url,
      '#attributes' => [
        'class' => ['matomo-site-kit-header__matomo'],
        'target' => '_blank',
        'rel' => 'noopener',
      ],
    ];
    return $header;
  }

}
