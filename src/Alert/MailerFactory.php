<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

use DomainSolutions\Settings\SettingsRepository;

final class MailerFactory
{
    public static function make(SettingsRepository $settings): PhpMailerMailer
    {
        $host = trim((string) ($settings->get('smtp_host', '') ?? ''));
        if ($host === '') {
            $host = SMTP_HOST;
        }
        $fromEmail = trim((string) ($settings->get('smtp_from_email', '') ?? ''));
        if ($fromEmail === '') {
            $fromEmail = SMTP_FROM_EMAIL;
        }
        $username = trim((string) ($settings->get('smtp_username', '') ?? ''));
        if ($username === '') {
            $username = SMTP_USERNAME;
        }
        $password = $settings->secret('smtp_password');
        if ($password === null || $password === '') {
            $password = SMTP_PASSWORD;
        }
        $fromName = trim((string) ($settings->get('smtp_from_name', '') ?? ''));
        if ($fromName === '') {
            $fromName = SMTP_FROM_NAME;
        }

        return new PhpMailerMailer(
            $host,
            $settings->int('smtp_port', SMTP_PORT),
            (string) ($settings->get('smtp_encryption', SMTP_ENCRYPTION) ?? SMTP_ENCRYPTION),
            $username,
            $password,
            $fromEmail,
            $fromName
        );
    }

    public static function isConfigured(SettingsRepository $settings): bool
    {
        $host = trim((string) ($settings->get('smtp_host', '') ?? '')) ?: SMTP_HOST;
        $from = trim((string) ($settings->get('smtp_from_email', '') ?? '')) ?: SMTP_FROM_EMAIL;

        return $host !== '' && $from !== '';
    }
}
