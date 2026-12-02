<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\matomo_site_kit\MatomoConnection;
use Drupal\matomo_site_kit\TrackingSettings;
use Drupal\node\NodeInterface;

/**
 * Adds an annotation to the Matomo graphs when content is published.
 */
class AnnotationHooks {

  public function __construct(
    protected TrackingSettings $settings,
    protected MatomoConnection $connection,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_ENTITY_TYPE_insert().
   */
  #[Hook('node_insert')]
  public function nodeInsert(NodeInterface $node): void {
    if ($node->isPublished()) {
      $this->annotate($node);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_update().
   */
  #[Hook('node_update')]
  public function nodeUpdate(NodeInterface $node): void {
    // The method came with Drupal 11.2, which deprecated the property.
    // @phpstan-ignore function.alreadyNarrowedType
    $original = method_exists($node, 'getOriginal') ? $node->getOriginal() : ($node->original ?? NULL);
    if ($node->isPublished() && $original instanceof NodeInterface && !$original->isPublished()) {
      $this->annotate($node);
    }
  }

  /**
   * Sends the annotation after the response, editors do not wait for Matomo.
   */
  protected function annotate(NodeInterface $node): void {
    $content_types = $this->settings->get('annotations.content_types') ?? [];
    if ($node->isSyncing() || !in_array($node->bundle(), $content_types, TRUE) || !$this->connection->canReport()) {
      return;
    }

    $note = strtr((string) $this->settings->get('annotations.format'), [
      '{content_type}' => (string) $this->entityTypeManager->getStorage('node_type')->load($node->bundle())?->label(),
      '{title}' => (string) $node->label(),
      '{url}' => $node->toUrl('canonical', ['absolute' => TRUE])->toString(TRUE)->getGeneratedUrl(),
      // Imported content may have lost its author.
      // @phpstan-ignore nullsafe.neverNull
      '{author}' => (string) $node->getOwner()?->getDisplayName(),
    ]);
    $date = date('Y-m-d');

    drupal_register_shutdown_function(fn () => $this->connection->call('Annotations.add', [
      'date' => $date,
      // The limit of Matomo.
      'note' => mb_substr($note, 0, 255),
    ]));
  }

}
