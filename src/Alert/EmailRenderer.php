<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

use DomainSolutions\I18n\Translator;

final class EmailRenderer
{
    public function __construct(private Translator $translator, private string $appUrl)
    {
    }

    /**
     * @param list<AlertIssue> $issues
     * @param list<string> $recipients
     */
    public function digest(array $issues, array $recipients): EmailMessage
    {
        $subject = $this->translator->t('alerts.email_subject', ['count' => count($issues)]);
        $text = $this->translator->t('alerts.email_intro') . "\n\n";
        $rows = '';

        foreach ($issues as $issue) {
            $text .= '[' . strtoupper($issue->severity) . '] ' . $issue->subject . "\n";
            foreach ($issue->context as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $text .= '  ' . $key . ': ' . $value . "\n";
            }
            $text .= "\n";

            $context = '';
            foreach ($issue->context as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $context .= '<li><strong>' . $this->e((string) $key) . ':</strong> ' . $this->e((string) $value) . '</li>';
            }
            $tone = $issue->severity === 'critical' ? '#dc2626' : ($issue->severity === 'warning' ? '#d97706' : '#2563eb');
            $rows .= '<tr><td style="padding:12px;border-bottom:1px solid #e2e8f0">'
                . '<span style="color:' . $tone . ';font-size:12px;text-transform:uppercase">' . $this->e($issue->severity) . '</span>'
                . '<div style="font-weight:600;margin:4px 0">' . $this->e($issue->subject) . '</div>'
                . '<ul style="margin:0;padding-left:18px;color:#475569;font-size:14px">' . $context . '</ul>'
                . '</td></tr>';
        }

        $text .= $this->appUrl !== '' ? $this->translator->t('alerts.email_footer') . "\n" . $this->appUrl . "\n" : '';
        $html = '<!doctype html><html><body style="font-family:system-ui,sans-serif;background:#f8fafc;padding:24px;color:#0f172a">'
            . '<div style="max-width:640px;margin:auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden">'
            . '<div style="background:#0f172a;color:#fff;padding:20px 24px">'
            . '<h1 style="font-size:20px;margin:0">' . $this->e(\APP_NAME) . '</h1>'
            . '<p style="margin:6px 0 0;color:#cbd5e1">' . $this->e($this->translator->t('alerts.email_intro')) . '</p></div>'
            . '<table style="width:100%;border-collapse:collapse">' . $rows . '</table>'
            . '<div style="padding:16px 24px;color:#64748b;font-size:12px">' . $this->e($this->translator->t('alerts.email_footer')) . '</div>'
            . '</div></body></html>';

        return new EmailMessage($recipients, $subject, $text, $html);
    }

    /**
     * @param list<string> $recipients
     */
    public function test(array $recipients): EmailMessage
    {
        $subject = '[' . APP_NAME . '] ' . $this->translator->t('alerts.test_subject');
        $text = $this->translator->t('alerts.test_body');
        $html = '<p>' . $this->e($text) . '</p>';

        return new EmailMessage($recipients, $subject, $text, $html);
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
