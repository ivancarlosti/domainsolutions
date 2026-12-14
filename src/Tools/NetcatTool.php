<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class NetcatTool implements ToolInterface
{
    public function __construct(private NetcatClient $client)
    {
    }

    public function id(): string
    {
        return 'nc';
    }

    public function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'nc',
            'nc',
            'Checks whether a TCP or UDP port answers, measures the connect time and prints any banner the service sends first.',
            'nc example.com 443',
            [
                'host' => ['type' => 'string', 'required' => true, 'description' => 'Hostname or IP address.', 'example' => 'example.com'],
                'port' => ['type' => 'integer', 'required' => true, 'description' => 'Port between 1 and 65535.', 'example' => 443],
                'protocol' => ['type' => 'string', 'required' => false, 'default' => 'tcp', 'enum' => ['tcp', 'udp'], 'description' => 'Transport protocol.'],
                'family' => ['type' => 'string', 'required' => false, 'default' => 'any', 'enum' => ['any', 'ipv4', 'ipv6'], 'description' => 'Address family to connect over; any prefers IPv4 when both resolve.'],
                'payload' => ['type' => 'string', 'required' => false, 'description' => 'Optional text sent immediately after connecting.', 'example' => "EHLO example.com\r\n"],
                'read_bytes' => ['type' => 'integer', 'required' => false, 'default' => 2048, 'description' => 'Maximum banner bytes to read (1-4096).'],
            ],
            [
                ['host' => 'example.com', 'port' => 443],
                ['host' => '192.0.2.10', 'port' => 25],
                ['host' => 'example.com', 'port' => 53, 'protocol' => 'udp'],
            ]
        );
    }

    public function run(array $params): ToolResult
    {
        $start = microtime(true);
        $host = ToolTarget::host((string) ($params['host'] ?? $params['target'] ?? ''));
        $port = ToolTarget::port($params['port'] ?? 0);
        $protocol = strtolower(trim((string) ($params['protocol'] ?? 'tcp')));
        if (!in_array($protocol, ['tcp', 'udp'], true)) {
            throw new ToolException('invalid_request', 'Protocol must be tcp or udp.');
        }
        $family = strtolower(trim((string) ($params['family'] ?? 'any')));
        if ($family === '') {
            $family = 'any';
        }
        if (!in_array($family, ['any', 'ipv4', 'ipv6'], true)) {
            throw new ToolException('invalid_request', 'Family must be any, ipv4 or ipv6.');
        }
        $payload = (string) ($params['payload'] ?? '');
        if (strlen($payload) > 1024) {
            throw new ToolException('invalid_request', 'The payload is limited to 1024 bytes.');
        }
        $readBytes = (int) ($params['read_bytes'] ?? 2048);

        $result = $this->client->probe($host, $port, $protocol, $payload, $readBytes, $family);

        $lines = [
            ';; <<>> Domain Solutions nc <<>> ' . $host . ' ' . $port . '/' . $protocol . ' (' . $result['family'] . ')',
            sprintf(
                'Connected to %s (%s) port %d/%s in %d ms',
                $result['host'],
                $result['remote_ip'],
                $result['port'],
                $result['protocol'],
                $result['connect_ms']
            ),
        ];
        if ($result['banner'] !== '') {
            $lines[] = '';
            $lines[] = $result['banner'];
        } else {
            $lines[] = '';
            $lines[] = 'No banner received.';
            if ($protocol === 'udp') {
                $lines[] = 'UDP has no handshake: a silent result does not prove the port is closed.';
            }
        }

        return new ToolResult(
            'nc',
            $host,
            [
                'port' => $port,
                'protocol' => $protocol,
                'family' => $result['family'],
                'remote_ip' => $result['remote_ip'],
                'connect_ms' => $result['connect_ms'],
                'bytes_read' => $result['bytes'],
                'banner_received' => $result['banner'] !== '',
            ],
            $result,
            [],
            implode("\n", $lines),
            null,
            DigTool::elapsed($start)
        );
    }
}
