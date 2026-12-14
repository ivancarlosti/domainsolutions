<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

use DomainSolutions\Http\HttpClientInterface;

/**
 * Registry of the operator tools exposed by the web UI and the REST API.
 */
final class Toolbox
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    public function __construct(ToolInterface ...$tools)
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->id()] = $tool;
        }
    }

    public static function default(HttpClientInterface $http, ?RdapClient $rdap = null): self
    {
        return new self(
            new DigTool(new SystemDnsResolver()),
            new NslookupTool(new SystemDnsResolver()),
            new DelvTool(new DohDnsResolver($http)),
            new RdapTool($rdap ?? new RdapClient($http)),
            new WhoisTool(new WhoisClient()),
            new NetcatTool(new NetcatClient())
        );
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->tools);
    }

    public function has(string $id): bool
    {
        return isset($this->tools[$id]);
    }

    public function get(string $id): ToolInterface
    {
        if (!isset($this->tools[$id])) {
            throw new ToolException('unsupported_tool', 'Unknown tool "' . $id . '".');
        }

        return $this->tools[$id];
    }

    /**
     * @return list<ToolDescriptor>
     */
    public function descriptors(): array
    {
        return array_values(array_map(
            static fn (ToolInterface $tool): ToolDescriptor => $tool->descriptor(),
            $this->tools
        ));
    }

    public function descriptor(string $id): ToolDescriptor
    {
        return $this->get($id)->descriptor();
    }

    /**
     * Runs a tool and converts expected failures into a ToolResult, so callers
     * never have to handle exceptions from arbitrary DNS/WHOIS/socket code.
     *
     * @param array<string, mixed> $params
     */
    public function run(string $id, array $params): ToolResult
    {
        $tool = $this->get($id);
        $target = '';
        if (isset($params['target']) && is_scalar($params['target'])) {
            $target = (string) $params['target'];
        } elseif (isset($params['host']) && is_scalar($params['host'])) {
            $target = (string) $params['host'];
        }

        try {
            return $tool->run($params);
        } catch (ToolException $e) {
            return ToolResult::failure($id, $target, $e->errorCode, $e->getMessage());
        }
    }
}
