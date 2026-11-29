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
     *   timeout?: int
     * } $options
     */
    public function request(string $method, string $url, array $options = []): HttpResponse;
}
