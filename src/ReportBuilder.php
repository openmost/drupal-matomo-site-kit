<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Turns Matomo reports into render arrays.
 *
 * Pages show a placeholder first, so that they never wait for Matomo.
 */
class ReportBuilder implements TrustedCallbackInterface {

  use StringTranslationTrait;

  /**
   * Lengths of the periods users can choose.
   */
  public const PERIODS = [7, 14, 28, 90];
  public const DEFAULT_PERIOD = 28;

  /**
   * Color of each channel, by referrer type, so that it never changes.
   */
  protected const CHANNEL_SLOTS = [1 => 1, 2 => 2, 3 => 3, 6 => 4, 7 => 5, 8 => 6];

  public function __construct(
    protected MatomoConnection $connection,
    protected TrackingSettings $settings,
    protected ChartBuilder $chartBuilder,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
    protected ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks(): array {
    return ['site', 'summary', 'url'];
  }

  /**
   * Defers a report until the rest of the page is sent.
   *
   * @param string $report
   *   One of the trusted callbacks.
   * @param array $arguments
   *   Its arguments.
   */
  public static function placeholder(string $report, array $arguments): array {
    return [
      // @phpstan-ignore renderCallback.invalidKeyValue
      '#lazy_builder' => [self::class . ':' . $report, $arguments],
      '#create_placeholder' => TRUE,
      '#lazy_builder_preview' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => t('Loading the figures from Matomo…'),
      ],
    ];
  }

  /**
   * Audience of the whole site.
   */
  public function site(int $days): array {
    if (!$this->connection->canReport()) {
      return $this->notConnected();
    }

    $period = $this->period($days);
    $daily = ['period' => 'day'] + $period;
    $reports = $this->connection->reports($this->siteRequests($days) + [
      'channels' => ['Referrers.getReferrerType', $period],
      'pages' => ['Actions.getPageUrls', $period + ['flat' => 1] + $this->top('nb_visits')],
      'events' => ['Events.getName', $period + $this->top('nb_events')],
      'performance' => ['PagePerformance.get', $daily],
    ]);
    if (!isset($reports['total'], $reports['daily'])) {
      return $this->unavailable();
    }

    return $this->report([
      'kpis' => $this->siteKpis($reports['total'], $reports['daily']),
      'audience' => $this->row('wide', [
        $this->card($this->t('Visits overview'), $this->evolution($reports['daily'], 'nb_visits', 'nb_pageviews')),
        $this->card($this->t('Acquisition'), $this->channels($reports['channels'] ?? [])),
      ]),
      'content' => $this->row('even', [
        $this->card($this->t('Top pages'), $this->topTable([
          'label' => $this->t('Page'),
          'nb_visits' => $this->t('Visits'),
          'nb_hits' => $this->t('Page views'),
        ], $reports['pages'] ?? [])),
        $this->card($this->t('Top events'), $this->topTable([
          'label' => $this->t('Event name'),
          'nb_visits' => $this->t('Visits'),
          'nb_events' => $this->t('Events'),
        ], $reports['events'] ?? [])),
      ]),
      'performance' => $this->card($this->t('Page performance'), $this->performance($reports['performance'] ?? [])),
    ]);
  }

  /**
   * Key figures of the site.
   */
  public function summary(): array {
    if (!$this->connection->canReport()) {
      return $this->notConnected();
    }
    $reports = $this->connection->reports($this->siteRequests(self::DEFAULT_PERIOD));
    if (!isset($reports['total'], $reports['daily'])) {
      return $this->unavailable();
    }
    return $this->report([
      'kpis' => $this->siteKpis($reports['total'], $reports['daily']),
      'link' => [
        '#type' => 'link',
        '#title' => $this->t('Last @days days, see the reports', ['@days' => self::DEFAULT_PERIOD]),
        '#url' => Url::fromRoute('matomo_site_kit.report'),
      ],
    ]);
  }

  /**
   * Audience of one page.
   */
  public function url(string $url, int $days): array {
    if (!$this->connection->canReport()) {
      return $this->notConnected();
    }
    $period = $this->period($days);
    $reports = $this->connection->reports([
      'total' => ['Actions.getPageUrl', $period + ['pageUrl' => $url]],
      'daily' => ['Actions.getPageUrl', ['period' => 'day', 'pageUrl' => $url] + $period],
    ]);
    if (!isset($reports['total'], $reports['daily'])) {
      return $this->unavailable();
    }

    $total = $this->rows($reports['total'])[0] ?? [];
    $daily = array_map(fn (mixed $rows): array => is_array($rows) ? $this->rows($rows)[0] ?? [] : [], $reports['daily']);
    return $this->report([
      'kpis' => $this->kpis([
        [$this->t('Page views'), 'nb_hits', $this->number(...)],
        [$this->t('Visits'), 'nb_visits', $this->number(...)],
        [$this->t('Exit rate'), 'exit_rate', $this->percentage(...)],
        [$this->t('Average time on page'), 'avg_time_on_page', $this->duration(...)],
      ], $total, $daily),
      'evolution' => $this->card($this->t('Visits overview'), $this->evolution($daily, 'nb_visits', 'nb_hits')),
      'url' => [
        '#type' => 'item',
        '#title' => $this->t('Measured address'),
        '#plain_text' => $url,
      ],
    ]);
  }

  /**
   * Address of the same period in Matomo, NULL when reports are not available.
   */
  public function matomoUrl(int $days): ?Url {
    if (!$this->connection->canReport()) {
      return NULL;
    }
    return Url::fromUri($this->settings->host() . '/index.php', [
      'query' => [
        'module' => 'CoreHome',
        'action' => 'index',
        'idSite' => $this->settings->siteId(),
      ] + $this->period($days),
    ]);
  }

  /**
   * Requests of the key figures, for the period and for each day.
   */
  protected function siteRequests(int $days): array {
    $parameters = $this->period($days) + ['showColumns' => 'nb_visits,nb_pageviews,bounce_rate,avg_time_on_site'];
    return [
      'total' => ['API.get', $parameters],
      'daily' => ['API.get', ['period' => 'day'] + $parameters],
    ];
  }

  /**
   * Key figures of the site.
   */
  protected function siteKpis(array $total, array $daily): array {
    return $this->kpis([
      [$this->t('Visits'), 'nb_visits', $this->number(...)],
      [$this->t('Page views'), 'nb_pageviews', $this->number(...)],
      [$this->t('Bounce rate'), 'bounce_rate', $this->percentage(...)],
      [$this->t('Average visit duration'), 'avg_time_on_site', $this->duration(...)],
    ], $total, $daily);
  }

  /**
   * Request parameters of a period that ends yesterday.
   */
  protected function period(int $days): array {
    $end = $this->time->getRequestTime() - 86400;
    $start = $end - 86400 * ($days - 1);
    return ['period' => 'range', 'date' => date('Y-m-d', $start) . ',' . date('Y-m-d', $end)];
  }

  /**
   * Request parameters of the first rows of a report.
   */
  protected function top(string $column): array {
    return ['filter_limit' => 10, 'filter_sort_column' => $column, 'filter_sort_order' => 'desc'];
  }

  /**
   * Wraps the parts of a report.
   */
  protected function report(array $parts): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['matomo-site-kit-report']],
      '#attached' => ['library' => ['matomo_site_kit/report']],
      // Matomo answers are cached by the connection.
      '#cache' => ['max-age' => 0],
    ] + $parts;
  }

  /**
   * Puts cards side by side on wide screens.
   */
  protected function row(string $layout, array $cards): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['matomo-site-kit-row', 'matomo-site-kit-row--' . $layout]],
    ] + $cards;
  }

  /**
   * Titles a part of the report.
   */
  protected function card(TranslatableMarkup $title, array $content): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['matomo-site-kit-card']],
      'title' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $title,
        '#attributes' => ['class' => ['matomo-site-kit-card__title']],
      ],
      'content' => $content,
    ];
  }

  /**
   * Shows metrics with their curve.
   *
   * @param array[] $metrics
   *   Label, report column and formatter of each metric.
   * @param array $total
   *   Values of the period, keyed by report column.
   * @param array[] $daily
   *   Values of each day.
   */
  protected function kpis(array $metrics, array $total, array $daily): array {
    $items = [];
    foreach ($metrics as [$label, $key, $format]) {
      $items[] = [
        'label' => $label,
        'value' => $format($total[$key] ?? 0),
      ] + $this->chartBuilder->sparkline($this->column($daily, $key));
    }
    return ['#theme' => 'matomo_site_kit_kpis', '#items' => $items];
  }

  /**
   * Draws the visits and the page views of each day.
   */
  protected function evolution(array $daily, string $visits, string $page_views): array {
    $series = [
      [
        'label' => $this->t('Visits'),
        'slot' => 1,
        'values' => $this->column($daily, $visits),
      ],
      [
        'label' => $this->t('Page views'),
        'slot' => 2,
        'values' => $this->column($daily, $page_views),
      ],
    ];
    if (array_sum(array_map(array_sum(...), array_column($series, 'values'))) <= 0) {
      return $this->noData();
    }
    return $this->chartBuilder->lines((string) $this->t('Visits and page views per day'), array_keys($daily), $series);
  }

  /**
   * Draws the share of each channel.
   */
  protected function channels(array $data): array {
    $slices = [];
    foreach ($this->rows($data) as $row) {
      if (!empty($row['nb_visits'])) {
        $slices[] = [
          'label' => $row['label'] ?? '',
          'slot' => self::CHANNEL_SLOTS[$row['referrer_type'] ?? 0] ?? 7,
          'value' => (int) $row['nb_visits'],
        ];
      }
    }
    return $slices ? $this->chartBuilder->donut((string) $this->t('Visits per channel'), (string) $this->t('Visits'), $slices) : $this->noData();
  }

  /**
   * Draws the time pages take to load.
   */
  protected function performance(array $daily): array {
    $metrics = [
      'avg_time_network' => $this->t('Network'),
      'avg_time_server' => $this->t('Server'),
      'avg_time_transfer' => $this->t('Transfer'),
      'avg_time_dom_processing' => $this->t('DOM processing'),
      'avg_time_dom_completion' => $this->t('DOM completion'),
      'avg_time_on_load' => $this->t('On load'),
    ];
    $series = [];
    foreach ($metrics as $key => $label) {
      $series[] = [
        'label' => $label,
        'slot' => count($series) + 1,
        'values' => $this->column($daily, $key),
      ];
    }
    if (array_sum(array_map(array_sum(...), array_column($series, 'values'))) <= 0) {
      return $this->noData();
    }
    return $this->chartBuilder->stackedBars((string) $this->t('Average page load time per day'), array_keys($daily), $series, ' s');
  }

  /**
   * Lists the first rows of a Matomo report.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup[] $columns
   *   Column titles keyed by report column, the label first.
   * @param array $data
   *   Rows of the report.
   */
  protected function topTable(array $columns, array $data): array {
    $header = [];
    foreach ($columns as $key => $title) {
      $header[] = ['data' => $title, 'class' => $key === 'label' ? [] : ['matomo-site-kit-table__number']];
    }
    $rows = [];
    foreach ($this->rows($data) as $item) {
      $row = [];
      foreach (array_keys($columns) as $key) {
        $row[] = $key === 'label'
          ? (string) ($item[$key] ?? '')
          : ['data' => $this->number($item[$key] ?? 0), 'class' => ['matomo-site-kit-table__number']];
      }
      $rows[] = $row;
    }
    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#empty' => $this->t('No data for this period.'),
      '#attributes' => ['class' => ['matomo-site-kit-table']],
    ];
  }

  /**
   * Reads one column of daily reports, Matomo omits it on days without visit.
   *
   * @return float[]
   *   One value per day.
   */
  protected function column(array $daily, string $key): array {
    return array_values(array_map(static fn (mixed $row): float => is_array($row) && is_scalar($row[$key] ?? NULL) ? (float) $row[$key] : 0.0, $daily));
  }

  /**
   * Keeps the rows of a report, whatever Matomo has answered.
   *
   * @return array[]
   *   The rows.
   */
  protected function rows(array $data): array {
    return array_values(array_filter($data, is_array(...)));
  }

  /**
   * Formats a number.
   */
  protected function number(int|float|string $value): string {
    return ChartBuilder::number((float) $value);
  }

  /**
   * Formats a percentage, Matomo may have done it.
   */
  protected function percentage(int|float|string $value): string {
    return rtrim((string) $value, '%') . '%';
  }

  /**
   * Formats a number of seconds.
   */
  protected function duration(int|float|string $value): string {
    return (string) $this->dateFormatter->formatInterval((int) $value);
  }

  /**
   * Message shown in a card without data.
   */
  protected function noData(): array {
    return ['#markup' => $this->t('No data for this period.')];
  }

  /**
   * Message shown before a token is saved.
   */
  protected function notConnected(): array {
    return [
      '#markup' => $this->t('Add a site ID and an auth token in the <a href=":url">Matomo Site Kit settings</a> to see your reports here.', [
        ':url' => Url::fromRoute('matomo_site_kit.settings')->toString(),
      ]),
    ];
  }

  /**
   * Message shown when Matomo does not answer.
   */
  protected function unavailable(): array {
    if (!$this->moduleHandler->moduleExists('dblog')) {
      return ['#markup' => $this->t('Matomo did not answer. The reason is in the log.')];
    }
    return [
      '#markup' => $this->t('Matomo did not answer. The reason is in the <a href=":url">recent log messages</a>.', [
        ':url' => Url::fromRoute('dblog.overview')->toString(),
      ]),
    ];
  }

}
