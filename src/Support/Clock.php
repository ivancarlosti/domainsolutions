<?php

declare(strict_types=1);

namespace DomainSolutions\Support;

use DateTimeImmutable;
use DateTimeZone;

final class Clock
{
    public function __construct(private ?DateTimeImmutable $fixed = null)
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->fixed ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }
}
