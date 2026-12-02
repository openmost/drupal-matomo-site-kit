<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit;

use Drupal\Core\Datetime\DateFormatterInterface;

/**
 * Draws charts in SVG, so that no JavaScript library is needed.
 *
 * Coordinates are percentages of the plot, which is stretched by the browser.
 * Series have a color slot, from 1 to 7, defined in the style sheet.
 */
class ChartBuilder {

  /**
   * Highest number of dates written under a chart.
   */
  protected const MAX_DATE_LABELS = 6;

  public function __construct(protected DateFormatterInterface $dateFormatter) {}

  /**
   * Small curve without axis.
   *
   * @param float[] $values
   *   One value per day.
   *
   * @return array{line: string, area: string}
   *   Data of the two SVG paths, empty without data.
   */
  public function sparkline(array $values): array {
    if (count($values) < 2 || max($values) <= 0) {
      return ['line' => '', 'area' => ''];
    }
    // The margins keep the stroke inside the drawing.
    $line = $this->path(array_map(static fn (float $y): float => 5 + $y * 0.9, $this->heights($values, max($values))));
    return ['line' => $line, 'area' => $line . 'L100 100L0 100Z'];
  }

  /**
   * One line per series.
   *
   * @param string $title
   *   Title for screen readers.
   * @param string[] $dates
   *   Dates, as YYYY-MM-DD.
   * @param array[] $series
   *   Items with label, slot and values.
   */
  public function lines(string $title, array $dates, array $series): array {
    $scale = $this->scale(max(array_map(max(...), array_column($series, 'values'))), 1);
    $count = count($dates);
    foreach ($series as &$item) {
      $item['heights'] = $this->heights($item['values'], $scale['max']);
      $item['path'] = $this->path($item['heights']);
    }
    unset($item);
    return $this->chart('lines', $title, $dates, $series, $scale['ticks'], static fn (int $index): float => 100 * $index / max(1, $count - 1));
  }

  /**
   * One bar per day, made of the stacked series.
   *
   * @param string $title
   *   Title for screen readers.
   * @param string[] $dates
   *   Dates, as YYYY-MM-DD.
   * @param array[] $series
   *   Items with label, slot and values, the first one at the bottom.
   * @param string $suffix
   *   Unit written after the values.
   */
  public function stackedBars(string $title, array $dates, array $series, string $suffix): array {
    $totals = array_map(static fn (int $index): float => array_sum(array_map(static fn (array $item): float => $item['values'][$index], $series)), array_keys($dates));
    $scale = $this->scale(max($totals));
    $band = 100 / count($dates);
    $bottoms = array_fill(0, count($dates), 100.0);
    foreach ($series as &$item) {
      $item['bars'] = [];
      foreach ($item['values'] as $index => $value) {
        $height = 100 * $value / $scale['max'];
        $bottoms[$index] -= $height;
        if ($height > 0) {
          $item['bars'][] = [
            'x' => round($band * ($index + 0.15), 3),
            'y' => round($bottoms[$index], 3),
            'width' => round($band * 0.7, 3),
            'height' => round($height, 3),
          ];
        }
      }
    }
    unset($item);
    return $this->chart('bars', $title, $dates, $series, $scale['ticks'], static fn (int $index): float => $band * ($index + 0.5), $suffix);
  }

  /**
   * Shares of a total.
   *
   * @param string $title
   *   Title for screen readers.
   * @param string $total_label
   *   What is counted.
   * @param array[] $slices
   *   Items with label, slot and value.
   */
  public function donut(string $title, string $total_label, array $slices): array {
    $total = array_sum(array_column($slices, 'value'));
    $start = 0;
    foreach ($slices as &$slice) {
      $share = 100 * $slice['value'] / $total;
      // A thin gap separates the slices, except the ones it would hide.
      $slice['length'] = round(count($slices) > 1 && $share > 1.5 ? $share - 0.6 : $share, 3);
      // Circles start at three o'clock, this one starts at noon.
      $slice['offset'] = round(25 - $start, 3);
      $slice['share'] = round($share, $share < 1 ? 1 : 0) . '%';
      $slice['value'] = self::number($slice['value']);
      $start += $share;
    }
    unset($slice);
    return [
      '#theme' => 'matomo_site_kit_donut',
      '#title' => $title,
      '#total' => self::number($total),
      '#total_label' => $total_label,
      '#slices' => $slices,
    ];
  }

  /**
   * Formats a number.
   */
  public static function number(int|float $value): string {
    return number_format($value, floor($value) == $value ? 0 : 2, '.', "\u{202F}");
  }

  /**
   * Gathers what both charts with axes have in common.
   */
  protected function chart(string $type, string $title, array $dates, array $series, array $ticks, \Closure $position, string $suffix = ''): array {
    $step = (int) ceil(count($dates) / self::MAX_DATE_LABELS);
    $days = [];
    foreach ($dates as $index => $date) {
      $days[] = [
        'label' => $this->dateFormatter->format((int) strtotime($date . ' 12:00'), 'custom', 'j M'),
        'x' => round($position($index), 3),
        'visible' => $index % $step === 0,
        'values' => array_map(static fn (array $item): array => [
          'text' => self::number($item['values'][$index]) . $suffix,
          'y' => $item['heights'][$index] ?? NULL,
        ], $series),
      ];
    }
    return [
      '#theme' => 'matomo_site_kit_chart',
      '#type' => $type,
      '#title' => $title,
      '#series' => $series,
      '#days' => $days,
      '#ticks' => array_map(static fn (array $tick): array => ['label' => $tick['label'] . $suffix] + $tick, $ticks),
      '#attached' => ['library' => ['matomo_site_kit/chart']],
    ];
  }

  /**
   * Rounds the axis to a few readable steps.
   *
   * @param float $max
   *   Highest value.
   * @param float $min_step
   *   Smallest step, 1 for numbers of visits.
   */
  protected function scale(float $max, float $min_step = 0): array {
    $max = $max > 0 ? $max : 1;
    $magnitude = 10 ** floor(log10($max / 4));
    $step = $magnitude;
    foreach ([1, 2, 5, 10] as $factor) {
      $step = $magnitude * $factor;
      if ($step * 4 >= $max) {
        break;
      }
    }
    $step = max($step, $min_step);
    $count = (int) ceil(round($max / $step, 6));
    $ticks = [];
    for ($i = 0; $i <= $count; $i++) {
      $ticks[] = [
        'label' => self::number(round($i * $step, 4)),
        'y' => round(100 - 100 * $i / $count, 3),
      ];
    }
    return ['max' => $count * $step, 'ticks' => $ticks];
  }

  /**
   * Distance between the values and the top of the plot.
   */
  protected function heights(array $values, float $max): array {
    return array_map(static fn (float $value): float => round(100 - 100 * $value / $max, 3), array_values($values));
  }

  /**
   * Joins points spread over the width of the plot.
   */
  protected function path(array $heights): string {
    $last = max(1, count($heights) - 1);
    $points = [];
    foreach ($heights as $index => $y) {
      $points[] = round(100 * $index / $last, 3) . ' ' . $y;
    }
    return 'M' . implode('L', $points);
  }

}
