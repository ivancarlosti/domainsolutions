<?php

declare(strict_types=1);

namespace DomainSolutions\Security;

final class Crypto
{
    private const PREFIX = 'enc:v1:';

    public static function isConfigured(): bool
    {
        return APP_SECRET !== '';
    }

    public static function encrypt(string $plaintext): string
    {
        if (!self::isConfigured()) {
            throw new \RuntimeException('APP_SECRET is required to encrypt secrets.');
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, self::key());

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    public static function decrypt(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        if (!str_starts_with($value, self::PREFIX)) {
            return $value;
        }

        if (!self::isConfigured()) {
            return null;
        }

        $raw = base64_decode(substr($value, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($cipher, $nonce, self::key());

        return $plain === false ? null : $plain;
    }

    public static function mask(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $tail = substr($value, -4);

        return '••••••••' . $tail;
    }

    private static function key(): string
    {
        return hash('sha256', APP_SECRET, true);
    }
}
