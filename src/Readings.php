<?php

declare(strict_types=1);

namespace Drupal\site_failure_alerts;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use GuzzleHttp\ClientInterface;

/**
 * What the checks read.
 *
 * Counts and dates only: never a name, an address, an amount or the content of
 * any order, submission or message. A reading the site cannot give is NULL
 * ("not measured here"), never zero.
 */
final class Readings {

  public function __construct(
    private Connection $db,
    private StateInterface $state,
    private EntityTypeManagerInterface $entityTypeManager,
    private ClientInterface $httpClient,
  ) {}

  /**
   * Collects every enabled reading.
   *
   * @param array<string,mixed> $settings
   *   Normalised settings.
   * @param string $homeUrl
   *   The front page to open ('' = not measured).
   * @param int $now
   *   Current time.
   *
   * @return array<string,mixed>
   *   Readings.
   */
  public function collect(array $settings, string $homeUrl, int $now): array {
    $on = $settings['enabled'];
    return [
      'cron' => !empty($on['cron']) ? $this->cron($now) : NULL,
      'orders' => (!empty($on['orders']) || !empty($on['stuck'])) ? $this->orders($settings, $now) : NULL,
      'forms' => !empty($on['forms']) ? $this->forms($now) : NULL,
      'mail' => !empty($on['mail']) ? ['failed_24h' => self::mailFailures24h($this->state, $now)] : NULL,
      'home' => !empty($on['home']) && $homeUrl !== '' ? $this->home($homeUrl) : NULL,
      'admins' => $this->admins(),
    ];
  }

  /**
   * Hours since cron last ran.
   */
  public function cron(int $now): array {
    $last = (int) $this->state->get('system.cron_last', 0);
    return ['last_age_h' => $last > 0 ? intdiv(max(0, $now - $last), 3600) : NULL];
  }

  /**
   * Drupal Commerce orders: count, last placed, placed but not fulfilled.
   */
  public function orders(array $settings, int $now): ?array {
    if (!$this->db->schema()->tableExists('commerce_order')) {
      return NULL;
    }
    try {
      $q = $this->db->select('commerce_order', 'o');
      $q->condition('o.placed', $now - 30 * 86400, '>=');
      $q->condition('o.state', ['draft', 'canceled'], 'NOT IN');
      $q->addExpression('COUNT(*)', 'n');
      $q->addExpression('MAX(o.placed)', 'last');
      $row = $q->execute()->fetchAssoc();

      $s = $this->db->select('commerce_order', 'o');
      $s->condition('o.state', ['validation', 'fulfillment'], 'IN');
      $s->condition('o.placed', $now - $settings['stuck_days'] * 86400, '<');
      $stuck = (int) $s->countQuery()->execute()->fetchField();

      $last = $row && $row['last'] !== NULL ? (int) $row['last'] : NULL;
      return [
        'n_30d' => (int) ($row['n'] ?? 0),
        'last_age_h' => $last === NULL ? NULL : intdiv(max(0, $now - $last), 3600),
        'stuck' => $stuck,
      ];
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  /**
   * Webform submissions and stored contact messages.
   */
  public function forms(int $now): ?array {
    $sources = [
      // Table => [created column, extra condition].
      'webform_submission' => ['created', ['in_draft', 0]],
      'contact_message' => ['created', NULL],
    ];
    $n = 0;
    $last = NULL;
    $any = FALSE;
    foreach ($sources as $table => [$col, $cond]) {
      if (!$this->db->schema()->tableExists($table)) {
        continue;
      }
      try {
        $q = $this->db->select($table, 't');
        $q->condition("t.$col", $now - 30 * 86400, '>=');
        if ($cond) {
          $q->condition('t.' . $cond[0], $cond[1]);
        }
        $q->addExpression('COUNT(*)', 'n');
        $q->addExpression("MAX(t.$col)", 'last');
        $row = $q->execute()->fetchAssoc();
        $any = TRUE;
        $n += (int) ($row['n'] ?? 0);
        if ($row && $row['last'] !== NULL) {
          $last = max((int) $last, (int) $row['last']);
        }
      }
      catch (\Throwable $e) {
        continue;
      }
    }
    if (!$any) {
      return NULL;
    }
    return ['n_30d' => $n, 'last_age_h' => $last === NULL ? NULL : intdiv(max(0, $now - $last), 3600)];
  }

  /**
   * Active accounts that hold an administrator role, plus user 1.
   */
  public function admins(): ?array {
    try {
      $roles = [];
      foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
        if ($role->isAdmin()) {
          $roles[] = $role->id();
        }
      }
      $q = $this->entityTypeManager->getStorage('user')->getQuery()->accessCheck(FALSE);
      $or = $q->orConditionGroup()->condition('uid', 1);
      if ($roles) {
        $or->condition('roles', $roles, 'IN');
      }
      $n = (int) $q->condition('status', 1)->condition($or)->count()->execute();
      return ['n' => $n];
    }
    catch (\Throwable $e) {
      return NULL;
    }
  }

  /**
   * Opens the front page.
   */
  public function home(string $url): array {
    try {
      $res = $this->httpClient->request('GET', $url, [
        'timeout' => 20,
        'http_errors' => FALSE,
        'allow_redirects' => TRUE,
        'headers' => ['User-Agent' => 'Site Failure Alerts (self-check)'],
      ]);
      return [
        'code' => $res->getStatusCode(),
        'text_n' => Rules::visibleTextLength((string) $res->getBody()),
        'error' => '',
      ];
    }
    catch (\Throwable $e) {
      $msg = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
      $msg = preg_replace('/\s*\(see https?:[^)]*\).*$/', '', $msg) ?? $msg;
      return ['code' => 0, 'text_n' => 0, 'error' => mb_substr($msg, 0, 160)];
    }
  }

  /**
   * The front page URL, or '' when the site does not know its own address.
   */
  public static function frontUrl(string $configured): string {
    if ($configured !== '') {
      return preg_match('#^https?://#i', $configured) ? $configured : '';
    }
    try {
      $url = Url::fromRoute('<front>')->setAbsolute()->toString();
    }
    catch (\Throwable $e) {
      return '';
    }
    $host = (string) parse_url($url, PHP_URL_HOST);
    // Under cron from the command line without --uri, Drupal calls itself "default".
    return ($host === '' || $host === 'default') ? '' : $url;
  }

  /**
   * Records one failed e-mail: the time only.
   */
  public static function recordMailFailure(StateInterface $state, int $now): void {
    $list = (array) $state->get('site_failure_alerts.mail_failures', []);
    $list[] = $now;
    $state->set('site_failure_alerts.mail_failures', array_slice($list, -500));
  }

  /**
   * Failed e-mails in the last 24 hours; older entries are dropped.
   */
  public static function mailFailures24h(StateInterface $state, int $now): int {
    $list = (array) $state->get('site_failure_alerts.mail_failures', []);
    $keep = array_values(array_filter($list, static fn ($t) => (int) $t >= $now - 86400));
    if (count($keep) !== count($list)) {
      $state->set('site_failure_alerts.mail_failures', $keep);
    }
    return count($keep);
  }

}
