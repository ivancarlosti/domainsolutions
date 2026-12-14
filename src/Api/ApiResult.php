<?php

declare(strict_types=1);

namespace DomainSolutions\Api;

final class ApiResult
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $payload,
        public readonly array $headers = []
    ) {
    }

    public function json(): string
    {
        $encoded = json_encode(
            $this->payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );

        return $encoded === false ? '{"error":{"code":"encoding_error","message":"The response could not be encoded."}}' : $encoded;
    }
}
