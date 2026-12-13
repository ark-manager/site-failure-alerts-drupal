<?php

declare(strict_types=1);

namespace Drupal\site_failure_alerts\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\site_failure_alerts\Rules;
use Drupal\site_failure_alerts\Watch;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings, open problems, and the test e-mail button.
 */
final class SettingsForm extends ConfigFormBase {

  /**
   * The watch.
   */
  private Watch $watch;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->watch = $container->get('site_failure_alerts.watch');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'site_failure_alerts_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['site_failure_alerts.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('site_failure_alerts.settings');
    $s = Rules::normalise($config->get('checks'));
    $st = $this->watch->lastState();

    $open = (array) ($st['texts'] ?? []);
    $form['status'] = [
      '#type' => 'details',
      '#title' => $this->t('Now'),
      '#open' => TRUE,
    ];
    $items = [];
    foreach ($open as $k => $text) {
      $items[] = (Watch::LABELS[$k] ?? $k) . ' — ' . $text;
    }
    $form['status']['list'] = [
      '#theme' => 'item_list',
      '#items' => $items ?: [$this->t('No silent failures found.')],
    ];
    $form['status']['last'] = [
      '#markup' => '<p>' . (isset($st['last_run'])
        ? $this->t('Last check: @when.', ['@when' => date('Y-m-d H:i', (int) $st['last_run'])])
        : $this->t('Not checked yet: the first check runs with the next cron.')) . '</p>',
    ];

    $form['recipients'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Send alerts to'),
      '#description' => $this->t('Comma-separated. Empty = the site e-mail address.'),
      '#default_value' => (string) $config->get('recipients'),
      '#maxlength' => 1024,
    ];

    $labels = [
      'cron' => $this->t('Cron stopped'),
      'orders' => $this->t('No new orders (Drupal Commerce)'),
      'stuck' => $this->t('Placed orders waiting to be fulfilled'),
      'forms' => $this->t('Forms went silent (Webform, stored contact messages)'),
      'mail' => $this->t('E-mails failing'),
      'home' => $this->t('Front page blank or not answering'),
      'admin' => $this->t('New administrator account'),
    ];
    $form['enabled'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Checks'),
      '#options' => $labels,
      '#default_value' => array_keys(array_filter($s['enabled'])),
    ];

    $numbers = [
      'cron_hours' => [$this->t('Hours without cron'), 1, 720],
      'orders_hours' => [$this->t('Hours without a new order'), 1, 720],
      'stuck_days' => [$this->t('Days an order may wait'), 1, 60],
      'forms_hours' => [$this->t('Hours without a form submission'), 1, 2160],
      'mail_failed_min' => [$this->t('Failed e-mails in 24 hours'), 1, 100000],
    ];
    foreach ($numbers as $key => [$title, $min, $max]) {
      $form[$key] = [
        '#type' => 'number',
        '#title' => $title,
        '#min' => $min,
        '#max' => $max,
        '#default_value' => $s[$key],
      ];
    }
    $form['home_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Page to open for the front page check'),
      '#description' => $this->t('Empty = the front page. Set it if cron runs from the command line without the site address.'),
      '#default_value' => (string) $config->get('home_url'),
    ];

    $form = parent::buildForm($form, $form_state);
    $form['actions']['test'] = [
      '#type' => 'submit',
      '#value' => $this->t('Send a test e-mail'),
      '#submit' => ['::sendTest'],
    ];
    $form['actions']['check'] = [
      '#type' => 'submit',
      '#value' => $this->t('Check now'),
      '#submit' => ['::checkNow'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $enabled = [];
    foreach (Rules::CHECKS as $c) {
      $enabled[$c] = !empty($form_state->getValue(['enabled', $c]));
    }
    $checks = Rules::normalise([
      'enabled' => $enabled,
      'cron_hours' => $form_state->getValue('cron_hours'),
      'orders_hours' => $form_state->getValue('orders_hours'),
      'stuck_days' => $form_state->getValue('stuck_days'),
      'forms_hours' => $form_state->getValue('forms_hours'),
      'mail_failed_min' => $form_state->getValue('mail_failed_min'),
    ]);
    $this->config('site_failure_alerts.settings')
      ->set('recipients', trim((string) $form_state->getValue('recipients')))
      ->set('home_url', trim((string) $form_state->getValue('home_url')))
      ->set('checks', $checks)
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Sends a test alert.
   */
  public function sendTest(array &$form, FormStateInterface $form_state): void {
    $to = $this->watch->recipients();
    if (!$to) {
      $this->messenger()->addError($this->t('There is no valid address to send to.'));
      return;
    }
    $ok = $this->watch->send('Site Failure Alerts test', 'This is a test. When a silent failure is found, the alert will arrive like this one.');
    $ok
      ? $this->messenger()->addStatus($this->t('Test e-mail sent to @to.', ['@to' => implode(', ', $to)]))
      : $this->messenger()->addError($this->t('The test e-mail could not be sent. This site cannot send e-mail right now.'));
  }

  /**
   * Runs the checks now.
   */
  public function checkNow(array &$form, FormStateInterface $form_state): void {
    $r = $this->watch->run('form');
    if (empty($r['ran'])) {
      $this->messenger()->addWarning($this->t('Another check is running right now.'));
      return;
    }
    $this->messenger()->addStatus($r['problems']
      ? $this->t('@n silent failure(s) found.', ['@n' => count($r['problems'])])
      : $this->t('No silent failures found.'));
  }

}
