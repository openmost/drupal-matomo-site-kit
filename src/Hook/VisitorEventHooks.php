<?php

declare(strict_types=1);

namespace Drupal\matomo_site_kit\Hook;

use Drupal\contact\MessageInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\matomo_site_kit\VisitorEvents;
use Drupal\user\UserInterface;
use Drupal\webform\WebformSubmissionInterface;

/**
 * Notes logins, logouts, registrations and the forms that Drupal accepted.
 */
class VisitorEventHooks {

  public function __construct(
    protected VisitorEvents $events,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * Implements hook_user_login().
   */
  #[Hook('user_login')]
  public function userLogin(UserInterface $account): void {
    $this->events->add('login', account: $account);
  }

  /**
   * Implements hook_user_logout().
   */
  #[Hook('user_logout')]
  public function userLogout(AccountInterface $account): void {
    $this->events->add('logout', account: $account);
  }

  /**
   * Implements hook_ENTITY_TYPE_insert().
   */
  #[Hook('user_insert')]
  public function userInsert(UserInterface $account): void {
    // Accounts created by an administrator are not registrations.
    if ($this->currentUser->isAnonymous()) {
      $this->events->add('sign_up', account: $account);
    }
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter().
   *
   * Core sends contact messages without storing them, so no entity hook runs.
   */
  #[Hook('form_contact_message_form_alter')]
  public function contactMessageFormAlter(array &$form): void {
    $form['actions']['submit']['#submit'][] = [self::class, 'submitContactMessage'];
  }

  /**
   * Submit handler of the contact forms.
   */
  public static function submitContactMessage(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    $message = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if ($message instanceof MessageInterface) {
      $contact_form = $message->getContactForm();
      \Drupal::service(VisitorEvents::class)->add('contact_form_submit', [
        'form_id' => (string) $contact_form->id(),
        'form_name' => (string) $contact_form->label(),
      ]);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_insert().
   */
  #[Hook('webform_submission_insert')]
  public function webformSubmissionInsert(WebformSubmissionInterface $submission): void {
    if (!$submission->isDraft()) {
      $this->addWebform($submission);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_update().
   */
  #[Hook('webform_submission_update')]
  public function webformSubmissionUpdate(WebformSubmissionInterface $submission): void {
    // Forms with several steps may save a draft first.
    if ($submission->getState() === WebformSubmissionInterface::STATE_COMPLETED) {
      $this->addWebform($submission);
    }
  }

  /**
   * Adds the event of a completed webform.
   */
  protected function addWebform(WebformSubmissionInterface $submission): void {
    $webform = $submission->getWebform();
    $this->events->add('webform_submit', [
      'form_id' => (string) $webform->id(),
      'form_name' => (string) $webform->label(),
    ]);
  }

}
