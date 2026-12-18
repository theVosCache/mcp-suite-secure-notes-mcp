<?php

declare(strict_types=1);

namespace App\SecureNotes\Projects;

/**
 * Project info changes an AI asked for (security review F7): the AI's own confirmation only proves it showed a
 * preview, so the change waits here until the user approves it in the project's viewer. In the service's memory only:
 * a restart drops them, and the AI asks again.
 */
final class InfoRequests
{
    /** @var array<string, array{id: string, project: string, client: string, values: array<string, mixed>, base: string, summary: string, changes: list<array<string, mixed>>}> */
    private array $requests = [];

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $changes  each changed field in full: label, before, after (as project_info shows them)
     */
    public function add(string $projectId, string $client, array $values, string $base, string $summary, array $changes = []): string
    {
        // One open request per project and client: a newer one replaces it.
        foreach ($this->requests as $id => $request) {
            if ($request['project'] === $projectId && $request['client'] === $client) {
                unset($this->requests[$id]);
            }
        }
        $id = 'ir-'.bin2hex(random_bytes(8));
        $this->requests[$id] = ['id' => $id, 'project' => $projectId, 'client' => $client, 'values' => $values, 'base' => $base, 'summary' => $summary, 'changes' => $changes];

        return $id;
    }

    /**
     * @return list<array{id: string, client: string, summary: string, changes: list<array<string, mixed>>}>
     */
    public function of(string $projectId): array
    {
        return array_values(array_map(
            fn (array $request): array => ['id' => $request['id'], 'client' => $request['client'], 'summary' => $request['summary'], 'changes' => $request['changes']],
            array_filter($this->requests, fn (array $request): bool => $request['project'] === $projectId),
        ));
    }

    /**
     * @return array{id: string, project: string, client: string, values: array<string, mixed>, base: string, summary: string, changes: list<array<string, mixed>>}|null
     */
    public function take(string $projectId, string $id): ?array
    {
        $request = $this->requests[$id] ?? null;
        if ($request === null || $request['project'] !== $projectId) {
            return null;
        }
        unset($this->requests[$id]);

        return $request;
    }

    public function clear(): void
    {
        $this->requests = [];
    }
}
