<?php

declare(strict_types=1);

namespace Drupal\site_failure_alerts\Logger;

use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\State\StateInterface;
use Drupal\site_failure_alerts\Readings;
use Psr\Log\LoggerInterface;

/**
 * Counts the errors Drupal logs on the "mail" channel ("Error sending email").
 *
 * Works whether or not Database Logging is enabled. Only the time is kept,
 * never the addresses in the message.
 */
final class MailFailureLogger implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * Guards against re-entering while the state write itself logs.
   */
  private bool $busy = FALSE;

  public function __construct(private StateInterface $state) {}

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if ($this->busy || ($context['channel'] ?? '') !== 'mail' || (int) $level > RfcLogLevel::ERROR) {
      return;
    }
    // The mail manager logs this once per failed send, whatever the mail plugin. Plugins
    // may log their own error on the same channel for the same send: not counted twice.
    if (!str_starts_with((string) $message, 'Error sending email')) {
      return;
    }
    $this->busy = TRUE;
    try {
      Readings::recordMailFailure($this->state, time());
    }
    catch (\Throwable $e) {
      // Never break mail sending for a watch.
    }
    finally {
      $this->busy = FALSE;
    }
  }

}
