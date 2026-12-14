<?php

declare(strict_types=1);

namespace DomainSolutions\Http;

interface HttpClientInterface
{
    /**
     * @param array{
     *   headers?: array<int, string>,
     *   body?: string,
     *   form?: array<string, string>,
     *   json?: array<string, mixed>,
     *   basic?: array{0: string, 1: string},
     *   retries?: int,
     *   timeout?: int,
     *   connect_timeout?: int,
     *   gate?: array{key: string, limit?: int, wait_ms?: int},
     *   cache?: array{key?: string, ttl?: int, wait_ms?: int}
     * } $options
     */
    public function request(string $method, string $url, array $options = []): HttpResponse;
}
