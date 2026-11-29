# Alerts

Alerts cover two operational risks:

* a domain in the registrar pool is approaching or past expiry;
* an enabled DDNS client has not checked in for too long.

## Configuration

Use **Settings -> Alert rules** or the environment seed values:

| Setting | Default | Meaning |
| --- | --- | --- |
| Enable alert e-mails | off | Master switch |
| Recipients | empty | Comma/space separated e-mail addresses |
| Domain expiry thresholds | `30,14,7,3,1` | Days before expiry |
| Silent DDNS after | `48` hours | No authenticated heartbeat |
| Repeat silent alerts | every `24` hours | While the client stays silent |
| Repeat expired-domain alerts | every `7` days | While the domain stays expired |

SMTP is configured separately. The SMTP password is encrypted with `APP_SECRET`.

## Deduplication

Every issue has a stable key:

* `domain_expiry:<threshold>:<provider>:<domain>`
* `domain_expired:<provider>:<domain>`
* `ddns_silent:<entry id>`

`alert_state` keeps first seen, last seen, last sent and resolved timestamps.

* A threshold alert is sent once when the domain crosses that threshold. It is
  not repeated while the same threshold remains.
* When a domain crosses the next threshold, a new key is created and a new alert
  is sent.
* Expired-domain and silent-client alerts repeat on their configured intervals.
* When an issue disappears, it is marked resolved. If it reappears later, the
  same key is reopened and can be sent again.

One digest e-mail groups all currently due issues. If delivery fails, `last_sent`
is not updated, so the next run retries. Delivery attempts are recorded in
`alert_log`.

## Preview and test

* **Preview** computes active and due issues without writing state or sending.
* **Send a test e-mail** validates SMTP independently of the master switch.
* The Alerts page shows active issues, delivery history and the last run result.

## Scheduled run

```cron
*/15 * * * * docker exec domainsolutions php /var/www/html/bin/domain-alerts.php
```

Useful flags:

```bash
php bin/domain-alerts.php --dry-run
php bin/domain-alerts.php --test=ops@example.com
```

The CLI exits non-zero when delivery fails. A skipped run (alerts disabled or no
recipients) prints the reason.

## Recipients and neutrality

A recipient list can contain display names in angle brackets; the address is
extracted and validated. Invalid addresses are ignored. Alerts are only sent when
at least one valid recipient exists.

## SMTP requirements

Set host, port, encryption (`tls`, `ssl` or `none`), sender address and optional
authentication. PHPMailer is used with TLS verification enabled. Test delivery
before enabling the master switch.
