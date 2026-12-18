<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

/**
 * An AI session (an MCP connection) bound to a viewer's code: it works on that viewer's container while the code
 * lives. Several sessions can bind to one code (decision 7).
 */
final class CodeBinding
{
    public function __construct(
        public readonly string $id,
        public readonly int $connection,
        public readonly string $client,
        public readonly string $codeId,
        public readonly int $viewer,
        public readonly string $target,
        public readonly int $since,
        public int $lastCall,
    ) {}

    /**
     * @return array<string, mixed> as the viewer lists it (never the code)
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'client' => $this->client,
            'since' => gmdate('Y-m-d\TH:i:s\Z', $this->since),
            'last_call' => gmdate('Y-m-d\TH:i:s\Z', $this->lastCall),
        ];
    }
}
