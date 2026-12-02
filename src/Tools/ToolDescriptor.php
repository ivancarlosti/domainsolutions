<?php

declare(strict_types=1);

namespace DomainSolutions\Tools;

final class ToolDescriptor
{
    /**
     * @param array<string, array<string, mixed>> $params
     * @param list<array<string, mixed>> $examples
     */
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $description,
        public readonly string $usage,
        public readonly array $params = [],
        public readonly array $examples = []
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'usage' => $this->usage,
            'params' => $this->params,
            'examples' => $this->examples,
        ];
    }
}
