<?php

declare(strict_types=1);

namespace DomainSolutions\Alert;

final class EmailMessage
{
    /**
     * @param list<string> $to
     */
    public function __construct(
        public readonly array $to,
        public readonly string $subject,
        public readonly string $text,
        public readonly string $html
    ) {
    }
}
