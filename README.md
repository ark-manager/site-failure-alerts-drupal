# Site Failure Alerts

The failures that cost the most make no noise. The site opens, uptime is green — and cron has not
run since Friday, the shop has taken no orders since the payment module was updated, or every
Webform notification has been bouncing since the SMTP password changed. Nobody notices until a
customer complains.

Site Failure Alerts checks every 15 minutes (with cron) and e-mails you when:

- **Cron stopped** — or never ran. Nothing scheduled is happening.
- **The shop stopped taking orders** — no new Drupal Commerce order for the hours you choose
  (only for shops that actually sell: at least 3 orders in the last 30 days).
- **Placed orders are left waiting** — in validation or fulfillment for more than the days you choose.
- **Forms went silent** — no Webform submissions or stored contact messages for the hours you choose
  (again, only when the forms are normally used).
- **E-mails are failing** — Drupal logged "Error sending email".
- **The front page is blank or not answering.**
- **A new administrator account appears** — the classic sign of a break-in.

You get one e-mail when something goes wrong and one when it is back to normal. Open problems also
show on **Reports → Status report** — because if e-mail is what broke, an e-mail cannot tell you.

**And if cron itself stops?** Then nothing run by cron can notice. So at most once every 15 minutes
an ordinary page request looks at when cron last ran (after the response has been sent) and runs
the checks only when cron has gone quiet.

## Install

1. `composer require drupal/site_failure_alerts` and enable the module.
2. Go to **Configuration → System → Site Failure Alerts**.
3. Check the alert address and press **Send a test e-mail**.

If cron runs from the command line (`drush cron`) without `--uri`, set the page to open for the
front page check, or that one check is skipped.

## Privacy

The checks count rows and read dates only — never names, addresses, amounts or the content of any
order, submission or message. The module calls no outside service: the only request it makes is to
your own front page, and the only thing that leaves the site is the alert e-mail.

## What it does not do

It watches one site with fixed thresholds you choose. It does not learn what is normal for each
site, rank problems across a portfolio, watch the server itself, or fix anything.

## Looking after many client sites?

[Agency Resource Keeper](https://www.ark-manager.com/) reads every site and server your agency looks
after — Drupal, WordPress, Laravel, Magento or any PHP — against its own normal, and gives your
team one prioritised list: what needs a person now, what can wait, and what can be left alone.

## Requirements

Drupal 10.3 or 11.

## Read more

- [Why we built it: thirty years of deciding what to fix first](https://www.ark-manager.com/why-we-built-it/)
- [Drupal cron not running: what quietly stops, and how to know the same day](https://www.ark-manager.com/drupal-cron-not-running/)
- [Free site failure alerts for every platform](https://www.ark-manager.com/free-site-failure-alerts/)
