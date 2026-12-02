<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\matomo_site_kit\ReportBuilder;

/**
 * Key figures of the site, for dashboards.
 */
#[Block(
  id: 'matomo_site_kit_summary',
  admin_label: new TranslatableMarkup('Matomo key figures'),
  category: new TranslatableMarkup('Matomo'),
)]
class SummaryBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'view matomo site kit reports');
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    return ReportBuilder::placeholder('summary', []);
  }

}
