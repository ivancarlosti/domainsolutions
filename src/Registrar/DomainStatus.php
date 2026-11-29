<?php

declare(strict_types=1);

namespace DomainSolutions\Registrar;

use DateTimeImmutable;
use DateTimeInterface;

enum DomainStatus: string
{
    case Active = 'active';
    case Expired = 'expired';
    case Pending = 'pending';
    case Transferring = 'transferring';
    case Redemption = 'redemption';
    case Quarantine = 'quarantine';
    case Deleted = 'deleted';
    case Unknown = 'unknown';

    public static function fromProvider(?string $raw, ?DateTimeInterface $expiresAt = null, ?DateTimeInterface $now = null): self
    {
        $value = strtolower(trim((string) $raw));
        $hadProhibitedStatus = str_contains($value, 'prohibited');
        if ($hadProhibitedStatus) {
            $tokens = preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $value = implode(' ', array_filter($tokens, static fn (string $token): bool => !str_contains($token, 'prohibited')));
            if ($value === '') {
                $value = 'active';
            }
        }

        $status = match (true) {
            str_contains($value, 'redemption') => self::Redemption,
            str_contains($value, 'quarantine'), str_contains($value, 'hold') => self::Quarantine,
            str_contains($value, 'expired') => self::Expired,
            str_contains($value, 'pendingdelete'), str_contains($value, 'pending delete'),
            str_contains($value, 'pending') => self::Pending,
            str_contains($value, 'transfer') => self::Transferring,
            str_contains($value, 'deleted') => self::Deleted,
            str_contains($value, 'active'), str_contains($value, 'ok'),
            str_contains($value, 'registered'), str_contains($value, 'live') => self::Active,
            default => self::Unknown,
        };

        if ($expiresAt !== null) {
            $reference = $now ?? new DateTimeImmutable('now');
            if ($expiresAt < $reference && $status !== self::Redemption) {
                return self::Expired;
            }
        }

        return $status;
    }

    public function labelKey(): string
    {
        return 'registrars.status_' . $this->value;
    }
}
