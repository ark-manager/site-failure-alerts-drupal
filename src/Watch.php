<?php

declare(strict_types=1);

namespace Drupal\site_failure_alerts;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * One run: read, compare with the owner's thresholds, tell what changed.
 *
 * New problems and the ones back to normal are e-mailed; an open problem is
 * never told twice.
 */
final class Watch {

  public const LABELS = [
    'cron' => 'Cron',
    'orders' => 'Orders',
    'stuck' => 'Waiting orders',
    'forms' => 'Forms',
    'mail' => 'E-mail',
    'home' => 'Front page',
    'admin' => 'Administrators',
  ];

  private const STATE = 'site_failure_alerts.state';

  public function __construct(
    private Readings $readings,
    private StateInterface $state,
    private ConfigFactoryInterface $configFactory,
    private LockBackendInterface $lock,
    private MailManagerInterface $mailManager,
    private LanguageManagerInterface $languageManager,
    private LoggerInterface $logger,
  ) {}

  /**
   * The owner's settings, normalised.
   *
   * @return array<string,mixed>
   *   Settings.
   */
  public function settings(): array {
    return Rules::normalise($this->configFactory->get('site_failure_alerts.settings')->get('checks'));
  }

  /**
   * Valid alert recipients (falls back to the site e-mail).
   *
   * @return list<string>
   *   Addresses.
   */
  public function recipients(): array {
    $raw = (string) $this->configFactory->get('site_failure_alerts.settings')->get('recipients');
    if (trim($raw) === '') {
      $raw = (string) $this->configFactory->get('system.site')->get('mail');
    }
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $a) {
      if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) {
        $out[] = $a;
      }
    }
    return array_values(array_unique($out));
  }

  /**
   * What the last run left.
   *
   * @return array<string,mixed>
   *   State.
   */
  public function lastState(): array {
    return (array) $this->state->get(self::STATE, []);
  }

  /**
   * Runs the checks.
   *
   * @param string $source
   *   Who asked: cron, web, form, drush.
   * @param int|null $now
   *   Current time.
   * @param list<string> $skip
   *   Checks not to run this time (they keep what the last run found).
   *
   * @return array<string,mixed>
   *   ['ran' => FALSE] when another run holds the lock.
   */
  public function run(string $source, ?int $now = NULL, array $skip = []): array {
    $now ??= time();
    if (!$this->lock->acquire('site_failure_alerts', 90)) {
      return ['ran' => FALSE];
    }
    try {
      $st = $this->lastState();
      $settings = $this->settings();
      foreach ($skip as $k) {
        $settings['enabled'][$k] = FALSE;
      }
      $home = empty($settings['enabled']['home']) ? '' : Readings::frontUrl((string) $this->configFactory->get('site_failure_alerts.settings')->get('home_url'));
      $readings = $this->readings->collect($settings, $home, $now);
      $ev = Rules::evaluate($readings, $settings, (array) ($st['memory'] ?? []));
      $problems = $ev['problems'];
      $texts = (array) ($st['texts'] ?? []);
      foreach ($skip as $k) {
        if (isset($st['open'][$k], $texts[$k])) {
          $problems[$k] = ['text' => (string) $texts[$k], 'event' => FALSE];
        }
      }
      $d = Rules::diff($problems, (array) ($st['open'] ?? []), $now);

      $sent = FALSE;
      if ($d['new'] || $d['cleared']) {
        $sent = $this->tell($d['new'], $d['cleared'], $problems);
        if (!$sent) {
          // The alert could not leave: keep the change pending for the next run.
          $d['open'] = (array) ($st['open'] ?? []);
        }
      }

      $this->state->set(self::STATE, [
        'open' => $d['open'],
        'texts' => array_map(static fn ($p) => $p['text'], array_filter($problems, static fn ($p) => !$p['event'])),
        'memory' => $sent || (!$d['new'] && !$d['cleared']) ? $ev['state'] : (array) ($st['memory'] ?? []),
        'last_run' => $now,
        'last_from' => $source,
      ]);
      return [
        'ran' => TRUE,
        'problems' => array_map(static fn ($p) => $p['text'], $problems),
        'new' => $d['new'],
        'cleared' => $d['cleared'],
        'sent' => $sent,
      ];
    }
    finally {
      $this->lock->release('site_failure_alerts');
    }
  }

  /**
   * E-mails the change.
   */
  private function tell(array $new, array $cleared, array $all): bool {
    $lines = [];
    foreach ($new as $k => $text) {
      $this->logger->warning('@label: @text', ['@label' => self::LABELS[$k] ?? $k, '@text' => $text]);
      $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $text;
    }
    foreach ($cleared as $k) {
      $this->logger->notice('@label: back to normal.', ['@label' => self::LABELS[$k] ?? $k]);
      $lines[] = '✓ ' . (self::LABELS[$k] ?? $k) . ' — back to normal.';
    }
    $still = array_diff_key($all, $new);
    if ($still) {
      $lines[] = '';
      $lines[] = 'Still open:';
      foreach ($still as $k => $p) {
        $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $p['text'];
      }
    }
    $site = (string) $this->configFactory->get('system.site')->get('name');
    $subject = $new
      ? sprintf('[%s] %d silent %s found', $site, count($new), count($new) === 1 ? 'failure' : 'failures')
      : sprintf('[%s] back to normal', $site);
    return $this->send($subject, implode("\n", $lines));
  }

  /**
   * Sends one alert (also used by the test button).
   */
  public function send(string $subject, string $body): bool {
    $to = $this->recipients();
    if (!$to) {
      $this->logger->warning('No recipients set: the alert was written to the log only.');
      return TRUE;
    }
    $site = (string) $this->configFactory->get('system.site')->get('name');
    $body .= "\n\n— Site Failure Alerts on " . $site . "\n\n"
      . "Looking after many client sites? Agency Resource Keeper reads every site and server\n"
      . "against its own normal and gives your team one prioritised list: https://www.ark-manager.com/\n";
    $res = $this->mailManager->mail(
      'site_failure_alerts',
      'alert',
      implode(', ', $to),
      $this->languageManager->getDefaultLanguage()->getId(),
      ['subject' => $subject, 'body' => $body],
    );
    return !empty($res['result']);
  }

}
