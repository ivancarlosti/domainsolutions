<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

use DateTimeImmutable;
use DateTimeZone;
use DomainSolutions\Ddns\DdnsRepository;
use DomainSolutions\I18n\Translator;
use DomainSolutions\Registrar\RegistrarRepository;
use DomainSolutions\Settings\SettingsRepository;
use DomainSolutions\Support\Clock;

final class AlertEngine
{
    public function __construct(
        private AlertRepository $alerts,
        private RegistrarRepository $domains,
        private DdnsRepository $ddns,
        private SettingsRepository $settings,
        private MailerInterface $mailer,
        private EmailRenderer $renderer,
        private Translator $translator,
        private Clock $clock
    ) {
    }

    public function run(bool $dryRun = false): AlertRunResult
    {
        if (!$this->settings->bool('alerts_enabled', ALERTS_ENABLED)) {
            return AlertRunResult::skipped('Alerts are disabled.');
        }

        $recipients = $this->recipients();
        if ($recipients === []) {
            return AlertRunResult::failure('No valid alert recipients are configured.');
        }

        $issues = $this->issues();
        $states = [];
        foreach ($issues as $issue) {
            $states[$issue->key] = $this->alerts->find($issue->key);
        }

        $repeatHours = $this->settings->int('alert_repeat_hours', ALERT_REPEAT_HOURS);
        $expiredRepeatDays = $this->settings->int('alert_expired_repeat_days', ALERT_EXPIRED_REPEAT_DAYS);
        $due = [];
        foreach ($issues as $issue) {
            if ($this->isDue($issue, $states[$issue->key] ?? null, $repeatHours, $expiredRepeatDays)) {
                $due[] = $issue;
            }
        }

        if ($dryRun) {
            return new AlertRunResult(true, false, count($issues), count($due), 0, 0);
        }

        foreach ($issues as $issue) {
            $this->alerts->upsert($issue);
        }
        $resolved = $this->alerts->resolveMissing(array_keys($states));
        if ($due === []) {
            return AlertRunResult::success(count($issues), 0, $resolved);
        }

        $message = $this->renderer->digest($due, $recipients);
        try {
            $this->mailer->send($message);
            $this->alerts->markSent(array_map(static fn (AlertIssue $issue): string => $issue->key, $due));
            $this->alerts->log('digest', implode(',', $recipients), $message->subject, count($due), 'sent');

            return AlertRunResult::success(count($issues), count($due), $resolved);
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            $this->alerts->log('digest', implode(',', $recipients), $message->subject, count($due), 'failed', $error);

            return AlertRunResult::failure($error, count($issues), count($due));
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function sendTest(string $to): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'Enter a valid e-mail address.'];
        }

        try {
            $message = $this->renderer->test([$to]);
            $this->mailer->send($message);
            $this->alerts->log('test', $to, $message->subject, 1, 'sent');

            return ['ok' => true, 'message' => 'Test e-mail sent.'];
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            $this->alerts->log('test', $to, 'Test e-mail', 1, 'failed', $error);

            return ['ok' => false, 'message' => $error];
        }
    }

    /**
     * @return list<AlertIssue>
     */
    private function issues(): array
    {
        $now = $this->clock->now();
        $thresholds = $this->settings->intList('alert_domain_days', ALERT_DOMAIN_DAYS);
        if ($thresholds === []) {
            $thresholds = [30, 14, 7, 3, 1];
        }

        $issues = [];

        foreach ($this->domains->forAlerts() as $row) {
            $expires = $this->date((string) $row['expires_at']);
            if ($expires === null) {
                continue;
            }
            $provider = (string) $row['provider'];
            $domain = strtolower((string) $row['domain']);
            $days = (int) floor(($expires->getTimestamp() - $now->getTimestamp()) / 86400);

            if ($expires < $now) {
                $issues[] = new AlertIssue(
                    'domain_expired:' . $provider . ':' . $domain,
                    'domain_expired',
                    'critical',
                    $this->translator->t('alerts.issue_domain_expired', ['domain' => $domain]),
                    [
                        'domain' => $domain,
                        'provider' => $provider,
                        'expires' => $this->translator->formatDate($expires, false),
                        'status' => (string) ($row['provider_status'] ?? $row['status'] ?? ''),
                    ]
                );
                continue;
            }

            $threshold = null;
            foreach ($thresholds as $candidate) {
                if ($days <= $candidate && ($threshold === null || $candidate < $threshold)) {
                    $threshold = $candidate;
                }
            }
            if ($threshold === null) {
                continue;
            }

            $severity = $threshold <= 3 ? 'critical' : ($threshold <= 14 ? 'warning' : 'info');
            $issues[] = new AlertIssue(
                'domain_expiry:' . $threshold . ':' . $provider . ':' . $domain,
                'domain_expiry',
                $severity,
                $this->translator->t('alerts.issue_domain_expiry', ['domain' => $domain, 'days' => max(0, $days)]),
                [
                    'domain' => $domain,
                    'provider' => $provider,
                    'expires' => $this->translator->formatDate($expires, false),
                    'days' => max(0, $days),
                ]
            );
        }

        $silentHours = max(1, $this->settings->int('alert_ddns_silent_hours', ALERT_DDNS_SILENT_HOURS));
        foreach ($this->ddns->silent($silentHours) as $row) {
            $lastSeen = $row['last_seen_at'] ?? $row['last_update'] ?? $row['created_at'] ?? null;
            if ($lastSeen === null) {
                continue;
            }
            $hours = (int) floor(($now->getTimestamp() - (new DateTimeImmutable((string) $lastSeen, new DateTimeZone('UTC')))->getTimestamp()) / 3600);
            $fqdn = (string) $row['ddns_fqdn'];
            $issues[] = new AlertIssue(
                'ddns_silent:' . (int) $row['id'],
                'ddns_silent',
                'warning',
                $this->translator->t('alerts.issue_ddns_silent', ['host' => $fqdn, 'hours' => max(1, $hours)]),
                [
                    'hostname' => $fqdn,
                    'last_seen' => $this->translator->formatDate($lastSeen),
                    'last_ip' => (string) ($row['last_ip'] ?? $row['last_ipv4'] ?? ''),
                ]
            );
        }

        return $issues;
    }


    private function isDue(AlertIssue $issue, ?array $state, int $repeatHours, int $expiredRepeatDays): bool
    {
        if ($state === null || ($state['last_sent_at'] ?? null) === null || ($state['resolved_at'] ?? null) !== null) {
            return true;
        }
        if ($issue->kind === 'domain_expiry') {
            return false;
        }

        $last = new DateTimeImmutable((string) $state['last_sent_at'], new DateTimeZone('UTC'));
        $cutoff = $issue->kind === 'domain_expired'
            ? $this->clock->now()->modify('-' . max(1, $expiredRepeatDays) . ' days')
            : $this->clock->now()->modify('-' . max(1, $repeatHours) . ' hours');

        return $last <= $cutoff;
    }

    /**
     * @return list<string>
     */
    private function recipients(): array
    {
        $raw = trim((string) ($this->settings->get('alert_recipients', '') ?? ''));
        if ($raw === '') {
            $raw = ALERT_TO;
        }

        $recipients = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
            if (preg_match('/[^<>\s]+@[^<>\s]+/', $candidate, $match) === 1 && filter_var($match[0], FILTER_VALIDATE_EMAIL)) {
                $recipients[] = $match[0];
            }
        }

        return array_values(array_unique($recipients));
    }

    private function date(string $value): ?DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }
}

