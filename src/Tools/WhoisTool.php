<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class WhoisTool implements ToolInterface
{
    public function __construct(private WhoisClient $client)
    {
    }

    public function id(): string
    {
        return 'whois';
    }

    public function descriptor(): ToolDescriptor
    {
        return new ToolDescriptor(
            'whois',
            'whois',
            'Queries the port 43 WHOIS service, following IANA and registry referrals to reach the registrar record.',
            'whois example.com',
            [
                'target' => ['type' => 'string', 'required' => true, 'description' => 'Domain name or IP address.', 'example' => 'example.com'],
                'server' => ['type' => 'string', 'required' => false, 'description' => 'Skip the IANA lookup and query this WHOIS server directly.', 'example' => 'whois.verisign-grs.com'],
            ],
            [
                ['target' => 'example.com'],
                ['target' => 'example.com', 'server' => 'whois.verisign-grs.com'],
            ]
        );
    }

    public function run(array $params): ToolResult
    {
        $start = microtime(true);
        $rawTarget = trim((string) ($params['target'] ?? ''));
        if (filter_var($rawTarget, FILTER_VALIDATE_IP) !== false) {
            $target = ToolTarget::ip($rawTarget);
        } else {
            $target = ToolTarget::domain($rawTarget);
        }
        $server = trim((string) ($params['server'] ?? ''));

        $lookup = $this->client->lookup($target, $server);
        $fields = $lookup['fields'];
        $lines = [
            ';; <<>> Domain Solutions whois <<>> ' . $target,
            ';; servers: ' . implode(' -> ', $lookup['hops']),
            ';; fields: ' . count($fields),
            '',
            $lookup['text'],
        ];

        return new ToolResult(
            'whois',
            $target,
            [
                'server' => $lookup['server'],
                'hops' => $lookup['hops'],
                'field_count' => count($fields),
                'registrar' => $fields['registrar'] ?? $fields['sponsoring registrar'] ?? null,
            ],
            ['fields' => $fields, 'hops' => $lookup['hops'], 'server' => $lookup['server']],
            [],
            mb_substr(implode("\n", $lines), 0, 30000),
            null,
            DigTool::elapsed($start)
        );
    }
}
