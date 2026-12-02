<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

/**
 * Classic WHOIS over TCP port 43 with referral chasing.
 *
 * The first query goes to the IANA server, which answers with a `refer:` line
 * for the TLD registry; the registry usually points at the registrar. Up to
 * three servers are visited, each with a connect/read timeout and a byte cap so
 * a slow or hostile server cannot hold a request open.
 */
final class WhoisClient
{
    private const IANA_SERVER = 'whois.iana.org';
    private const MAX_HOPS = 3;

    public function __construct(
        private int $timeout = 8,
        private int $maxBytes = 65536
    ) {
    }

    /**
     * @return array{server: string, hops: list<string>, text: string, fields: array<string, string>}
     */
    public function lookup(string $target, string $server = ''): array
    {
        $next = $server !== '' ? $this->validateServer($server) : self::IANA_SERVER;
        $hops = [];
        $parts = [];

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $text = $this->query($next, $target);
            $hops[] = $next;
            $parts[] = $text;

            $referral = $this->referral($text);
            if ($referral === null || in_array($referral, $hops, true)) {
                break;
            }
            $next = $referral;
        }

        $text = implode("\n\n", $parts);

        return [
            'server' => $hops[count($hops) - 1] ?? '',
            'hops' => $hops,
            'text' => $text,
            'fields' => $this->parse($text),
        ];
    }

    private function query(string $server, string $target): string
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            'tcp://' . $server . ':43',
            $errno,
            $errstr,
            $this->timeout
        );
        if ($socket === false) {
            throw new ToolException('upstream_error', 'Could not reach the WHOIS server ' . $server . ': ' . ($errstr !== '' ? $errstr : 'connection failed') . '.');
        }

        stream_set_timeout($socket, $this->timeout);
        fwrite($socket, $target . "\r\n");

        $data = '';
        while (!feof($socket) && strlen($data) < $this->maxBytes) {
            $chunk = fread($socket, 4096);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                $meta = stream_get_meta_data($socket);
                if ($meta['timed_out'] === true) {
                    break;
                }
                usleep(20000);
                continue;
            }
            $data .= $chunk;
        }
        fclose($socket);

        $data = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $data);
        if (trim($data) === '') {
            throw new ToolException('upstream_error', 'The WHOIS server ' . $server . ' returned an empty response.');
        }

        return mb_substr($data, 0, $this->maxBytes);
    }

    private function referral(string $text): ?string
    {
        $patterns = [
            '/^refer:\s*(\S+)/mi',
            '/^whois:\s*(\S+)/mi',
            '/^ReferralServer:\s*whois:\/\/(\S+)/mi',
            '/^Registrar WHOIS Server:\s*(\S+)/mi',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                $candidate = strtolower(trim($match[1]));
                if ($this->validateServer($candidate, false) !== null) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function validateServer(string $server, bool $throw = true): ?string
    {
        $server = strtolower(trim($server));
        $server = (string) preg_replace('#^whois://#', '', $server);
        $server = rtrim($server, '/');
        if (preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $server) !== 1) {
            if ($throw) {
                throw new ToolException('invalid_request', 'Enter a valid WHOIS server hostname, for example whois.verisign-grs.com.');
            }

            return null;
        }
        if (ToolTarget::isForbiddenAddress($server)) {
            if ($throw) {
                throw new ToolException('invalid_request', 'That WHOIS server is not allowed.');
            }

            return null;
        }

        // A hostname can resolve to loopback in a hostile DNS setup.
        $resolved = gethostbyname($server);
        if ($resolved !== $server && ToolTarget::isForbiddenAddress($resolved)) {
            if ($throw) {
                throw new ToolException('invalid_request', 'That WHOIS server resolves to a blocked address.');
            }

            return null;
        }

        return $server;
    }

    /**
     * @return array<string, string>
     */
    private function parse(string $text): array
    {
        $fields = [];
        foreach (preg_split('/[\r\n]+/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '%') || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([A-Za-z][A-Za-z0-9 \/-]{1,40}):\s*(.+)$/', $line, $match) !== 1) {
                continue;
            }
            $key = strtolower(trim($match[1]));
            $value = trim($match[2]);
            if ($value === '' || isset($fields[$key])) {
                continue;
            }
            $fields[$key] = $value;
        }

        return $fields;
    }
}
