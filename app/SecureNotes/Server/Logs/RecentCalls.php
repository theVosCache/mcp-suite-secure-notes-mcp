<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Logs;

/**
 * The AI calls of this service run per container, for "AI activity" in its viewer (tui.calls): when, which tool, which
 * AI session and how it ended. Never arguments, results or the code. In memory only; forgotten when the container locks.
 */
final class RecentCalls
{
    public const int KEPT = 50;

    /** @var array<string, list<array{time: string, tool: string, binding: string|null, outcome: string}>> newest first, by "kind:slug" */
    private array $calls = [];

    public function add(string $target, int $time, string $method, ?string $binding, string $outcome): void
    {
        $this->calls[$target] = [[
            'time' => gmdate('Y-m-d\TH:i:s\Z', $time),
            // As the AI's tools are called: notes.rows.add is notes_rows_add, project_info.get is project_info.
            'tool' => $method === 'project_info.get' ? 'project_info' : str_replace('.', '_', $method),
            'binding' => $binding,
            'outcome' => $outcome,
        ], ...array_slice($this->calls[$target] ?? [], 0, self::KEPT - 1)];
    }

    /**
     * @return list<array{time: string, tool: string, binding: string|null, outcome: string}>
     */
    public function of(string $target): array
    {
        return $this->calls[$target] ?? [];
    }

    public function forget(string $target): void
    {
        unset($this->calls[$target]);
    }

    public function clear(): void
    {
        $this->calls = [];
    }
}
