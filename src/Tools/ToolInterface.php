<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

interface ToolInterface
{
    public function id(): string;

    public function descriptor(): ToolDescriptor;

    /**
     * @param array<string, mixed> $params
     */
    public function run(array $params): ToolResult;
}
