<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

/**
 * TCP/UDP probe equivalent to `nc -vz` (optionally with a payload).
 *
 * Hostnames are resolved first so loopback, link-local and cloud-metadata
 * addresses can be refused before a socket is opened. RFC1918 LAN addresses
 * remain allowed because probing internal services is the point of the tool.
 */
final class NetcatClient
{
    public function __construct(
        private int $timeout = 5,
        private int $maxBytes = 4096
    ) {
    }

    /**
     * @return array{host: string, port: int, protocol: string, family: string, remote_ip: string, connect_ms: int, banner: string, bytes: int}
     */
    public function probe(string $host, int $port, string $protocol = 'tcp', string $payload = '', int $readBytes = 2048, string $family = 'any'): array
    {
        $protocol = $protocol === 'udp' ? 'udp' : 'tcp';
        $remote = $this->resolve($host, $family);
        $limit = min(max(1, $readBytes), $this->maxBytes);

        $start = microtime(true);
        $errno = 0;
        $errstr = '';
        $address = $protocol . '://' . (str_contains($remote, ':') ? '[' . $remote . ']' : $remote) . ':' . $port;
        $socket = @stream_socket_client($address, $errno, $errstr, $this->timeout);
        $connectMs = (int) round((microtime(true) - $start) * 1000);

        if ($socket === false) {
            throw new ToolException(
                'upstream_error',
                sprintf('Could not connect to %s:%d (%s).', $host, $port, $errstr !== '' ? $errstr : 'connection failed'),
                ['errno' => $errno, 'connect_ms' => $connectMs]
            );
        }

        stream_set_timeout($socket, $this->timeout);
        if ($payload !== '') {
            fwrite($socket, $payload);
        }
        $banner = $this->read($socket, $protocol, $limit);
        fclose($socket);

        return [
            'host' => $host,
            'port' => $port,
            'protocol' => $protocol,
            'family' => str_contains($remote, ':') ? 'ipv6' : 'ipv4',
            'remote_ip' => $remote,
            'connect_ms' => $connectMs,
            'banner' => $this->sanitize($banner),
            'bytes' => strlen($banner),
        ];
    }

    private function resolve(string $host, string $family): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $hostFamily = str_contains($host, ':') ? 'ipv6' : 'ipv4';
            if ($family !== 'any' && $family !== $hostFamily) {
                throw new ToolException('invalid_target', 'The target address does not match the requested family.');
            }
            if (ToolTarget::isForbiddenAddress($host)) {
                throw new ToolException('invalid_target', 'Loopback, link-local and metadata addresses are blocked.');
            }

            return $host;
        }

        $types = match ($family) {
            'ipv4' => [DNS_A => 'ip'],
            'ipv6' => [DNS_AAAA => 'ipv6'],
            default => [DNS_A => 'ip', DNS_AAAA => 'ipv6'],
        };
        $ips = [];
        foreach ($types as $type => $key) {
            $records = @dns_get_record($host, $type);
            if (!is_array($records)) {
                continue;
            }
            foreach ($records as $record) {
                if (isset($record[$key])) {
                    $ips[] = (string) $record[$key];
                }
            }
        }
        if ($ips === []) {
            throw new ToolException('upstream_error', 'Could not resolve ' . $host . ' to an IP address.');
        }
        foreach ($ips as $ip) {
            if (ToolTarget::isForbiddenAddress($ip)) {
                throw new ToolException('invalid_target', 'That hostname resolves to a loopback, link-local or metadata address.');
            }
        }

        return $ips[0];
    }

    /**
     * @param resource $socket
     */
    private function read($socket, string $protocol, int $limit): string
    {
        if ($protocol === 'udp') {
            $chunk = @fread($socket, $limit);

            return $chunk === false ? '' : $chunk;
        }

        $data = '';
        while (strlen($data) < $limit && !feof($socket)) {
            $chunk = fread($socket, min(1024, $limit - strlen($data)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function sanitize(string $data): string
    {
        $data = (string) preg_replace('/[^\P{C}\r\n\t]/u', '', $data);

        return mb_substr($data, 0, $this->maxBytes);
    }
}
