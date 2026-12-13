<?php

declare(strict_types=1);

namespace Drupal\site_failure_alerts\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Drupal\site_failure_alerts\Watch;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * If cron itself stops, nothing run by cron can notice.
 *
 * So, at most once every 15 minutes, an ordinary page request looks at when
 * cron last ran (after the response has been sent) and runs the checks only
 * when cron has gone quiet.
 */
final class CronFallbackSubscriber implements EventSubscriberInterface {

  private const EVERY = 900;

  public function __construct(private StateInterface $state, private Watch $watch) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::TERMINATE => ['onTerminate', -100]];
  }

  /**
   * Looks at cron, rarely and cheaply.
   */
  public function onTerminate(TerminateEvent $event): void {
    // Only real page requests: drush and other command-line runs also terminate a kernel.
    if (PHP_SAPI === 'cli' || !$event->isMainRequest()) {
      return;
    }
    try {
      $now = time();
      if ((int) $this->state->get('site_failure_alerts.web_look', 0) > $now - self::EVERY) {
        return;
      }
      $settings = $this->watch->settings();
      if (empty($settings['enabled']['cron'])) {
        return;
      }
      $last = (int) $this->state->get('system.cron_last', 0);
      if ($last > 0 && $now - $last < $settings['cron_hours'] * 3600) {
        return;
      }
      $this->state->set('site_failure_alerts.web_look', $now);
      // A page request does not open the front page itself.
      $this->watch->run('web', $now, ['home']);
    }
    catch (\Throwable $e) {
      // Never break the site for a watch, but say why it could not look.
      \Drupal::logger('site_failure_alerts')->error('The cron fallback check failed: @msg', ['@msg' => $e->getMessage()]);
    }
  }

}
