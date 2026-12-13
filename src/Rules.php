<?php

declare(strict_types=1);

namespace Drupal\site_failure_alerts;

/**
 * The rules: plain thresholds the site owner sets.
 *
 * No learning, no scoring: a reading either crosses the line the owner chose
 * or it does not. Pure PHP (no Drupal, no database, no HTTP), so it can be
 * proven without Drupal: see tests/rules_test.php.
 */
final class Rules {

  /**
   * Every check this module knows, in the order the e-mail shows them.
   */
  public const CHECKS = ['cron', 'orders', 'stuck', 'forms', 'mail', 'home', 'admin'];

  /**
   * A shop or a form must have had this many in 30 days before silence counts.
   */
  public const MIN_ACTIVITY_30D = 3;

  /**
   * A home page with fewer visible characters than this is treated as blank.
   */
  public const BLANK_TEXT_CHARS = 50;

  /**
   * Default settings.
   *
   * @return array<string,mixed>
   *   The defaults.
   */
  public static function defaults(): array {
    return [
      'enabled' => array_fill_keys(self::CHECKS, TRUE),
      'cron_hours' => 6,
      'orders_hours' => 24,
      'stuck_days' => 3,
      'forms_hours' => 72,
      'mail_failed_min' => 1,
    ];
  }

  /**
   * Clamps whatever was saved into sane numbers.
   *
   * @param mixed $in
   *   Raw settings.
   *
   * @return array<string,mixed>
   *   Normalised settings.
   */
  public static function normalise($in): array {
    $d = self::defaults();
    $in = is_array($in) ? $in : [];
    $out = $d;
    $en = isset($in['enabled']) && is_array($in['enabled']) ? $in['enabled'] : $d['enabled'];
    foreach (self::CHECKS as $c) {
      $out['enabled'][$c] = array_key_exists($c, $en) ? (bool) $en[$c] : TRUE;
    }
    $out['cron_hours'] = self::clamp($in['cron_hours'] ?? $d['cron_hours'], 1, 720);
    $out['orders_hours'] = self::clamp($in['orders_hours'] ?? $d['orders_hours'], 1, 720);
    $out['stuck_days'] = self::clamp($in['stuck_days'] ?? $d['stuck_days'], 1, 60);
    $out['forms_hours'] = self::clamp($in['forms_hours'] ?? $d['forms_hours'], 1, 2160);
    $out['mail_failed_min'] = self::clamp($in['mail_failed_min'] ?? $d['mail_failed_min'], 1, 100000);
    return $out;
  }

  /**
   * Turns readings into problems. A null reading = not measured, never a problem.
   *
   * @param array<string,mixed> $r
   *   Readings.
   * @param array<string,mixed> $s
   *   Normalised settings.
   * @param array<string,mixed> $state
   *   What the last run remembered: admins_n.
   *
   * @return array{problems: array<string,array{text:string,event:bool}>, state: array<string,mixed>}
   *   Problems found and the state to remember.
   */
  public static function evaluate(array $r, array $s, array $state): array {
    $on = $s['enabled'];
    $p = [];

    // 1. Cron stopped (or never ran): nothing scheduled happens.
    $c = $r['cron'] ?? NULL;
    if (!empty($on['cron']) && is_array($c)) {
      if ($c['last_age_h'] === NULL) {
        $p['cron'] = self::problem('Cron has never run on this site. Scheduled work (search indexing, clean-ups, update checks, queued e-mails) is not happening: set up a cron job or enable Automated Cron.');
      }
      elseif ($c['last_age_h'] >= $s['cron_hours']) {
        $p['cron'] = self::problem(sprintf('Cron last ran %d hours ago. Scheduled work is not happening: check the server cron job (or Automated Cron).', $c['last_age_h']));
      }
    }

    // 2. The shop stopped taking orders.
    $o = $r['orders'] ?? NULL;
    if (!empty($on['orders']) && is_array($o) && $o['n_30d'] >= self::MIN_ACTIVITY_30D
      && $o['last_age_h'] !== NULL && $o['last_age_h'] >= $s['orders_hours']) {
      $p['orders'] = self::problem(sprintf('No new orders for %d hours. In the last 30 days this shop took %d orders: check the checkout and the payment method.', $o['last_age_h'], $o['n_30d']));
    }

    // 3. Placed orders left waiting.
    if (!empty($on['stuck']) && is_array($o) && ($o['stuck'] ?? 0) >= 1) {
      $p['stuck'] = self::problem(sprintf(
        '%d placed %s been waiting to be fulfilled for more than %d days.',
        $o['stuck'],
        $o['stuck'] === 1 ? 'order has' : 'orders have',
        $s['stuck_days']
      ));
    }

    // 4. The forms went silent.
    $f = $r['forms'] ?? NULL;
    if (!empty($on['forms']) && is_array($f) && $f['n_30d'] >= self::MIN_ACTIVITY_30D
      && $f['last_age_h'] !== NULL && $f['last_age_h'] >= $s['forms_hours']) {
      $p['forms'] = self::problem(sprintf('No form submissions for %d hours. In the last 30 days the forms received %d: send a test submission and check that it arrives.', $f['last_age_h'], $f['n_30d']));
    }

    // 5. E-mails are failing.
    $m = $r['mail'] ?? NULL;
    if (!empty($on['mail']) && is_array($m) && $m['failed_24h'] >= $s['mail_failed_min']) {
      $p['mail'] = self::problem(sprintf(
        '%d %s from this site failed to send in the last 24 hours. Form and order notifications may not be arriving.',
        $m['failed_24h'],
        $m['failed_24h'] === 1 ? 'e-mail' : 'e-mails'
      ));
    }

    // 6. The front page does not answer properly.
    $h = $r['home'] ?? NULL;
    if (!empty($on['home']) && is_array($h)) {
      if ($h['error'] !== '') {
        $p['home'] = self::problem(sprintf('The front page did not answer (%s).', $h['error']));
      }
      elseif ($h['code'] !== 200) {
        $p['home'] = self::problem(sprintf('The front page answered with error %d.', $h['code']));
      }
      elseif ($h['text_n'] < self::BLANK_TEXT_CHARS) {
        $p['home'] = self::problem('The front page opens but shows almost nothing (a blank page).');
      }
    }

    // 7. A new administrator account appeared. An event, told once.
    $a = $r['admins'] ?? NULL;
    $prev = isset($state['admins_n']) ? (int) $state['admins_n'] : NULL;
    if (is_array($a)) {
      if (!empty($on['admin']) && $prev !== NULL && $a['n'] > $prev) {
        $p['admin'] = self::problem(sprintf('A new administrator account appeared: there are now %d administrators (there were %d). If nobody on your team created it, treat it as a break-in.', $a['n'], $prev), TRUE);
      }
      $state['admins_n'] = $a['n'];
    }

    return ['problems' => $p, 'state' => $state];
  }

  /**
   * What to send: new problems, and the ones that cleared.
   *
   * @param array<string,array{text:string,event:bool}> $problems
   *   Now.
   * @param array<string,int> $open
   *   Open since (timestamp), from the last run.
   * @param int $now
   *   Current time.
   *
   * @return array{new: array<string,string>, cleared: list<string>, open: array<string,int>}
   *   The change.
   */
  public static function diff(array $problems, array $open, int $now): array {
    $new = [];
    $cleared = [];
    $next = [];
    foreach ($problems as $k => $pr) {
      if (!isset($open[$k])) {
        $new[$k] = $pr['text'];
      }
      if (!$pr['event']) {
        $next[$k] = isset($open[$k]) ? (int) $open[$k] : $now;
      }
    }
    foreach ($open as $k => $since) {
      if (!isset($problems[$k])) {
        $cleared[] = (string) $k;
      }
    }
    return ['new' => $new, 'cleared' => $cleared, 'open' => $next];
  }

  /**
   * Visible text length of an HTML page.
   */
  public static function visibleTextLength(string $html): int {
    $t = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    $t = strip_tags($t);
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
    return mb_strlen(trim($t));
  }

  /**
   * Builds a problem.
   */
  private static function problem(string $text, bool $event = FALSE): array {
    return ['text' => $text, 'event' => $event];
  }

  /**
   * Clamps a number.
   *
   * @param mixed $v
   *   Value.
   */
  private static function clamp($v, int $lo, int $hi): int {
    $n = is_numeric($v) ? (int) $v : $lo;
    return max($lo, min($hi, $n));
  }

}
