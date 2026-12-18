<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

/**
 * An approved access token (decision 9): for one MCP connection and one project, until it expires, is revoked, or
 * that connection goes away. The service keeps the seals (master keys sealed to the MCP process's public key) only
 * until that process fetches them; it never holds an unsealed key for a token outside a call.
 */
final class AccessToken
{
    /**
     * @param  array<string, string>  $seals  container id => base64 sealed master key, until fetched
     * @param  list<string>  $containers  the container ids the token opens (the project and the spaces sealed)
     * @param  array<string, int>  $generations  container id => the vault generation its key was sealed for
     */
    public function __construct(
        public readonly string $id,
        public readonly int $connection,
        public readonly string $client,
        public readonly string $projectId,
        public readonly string $project,
        public readonly int $expiresAt,
        public array $seals,
        public readonly array $containers,
        public readonly array $generations = [],
    ) {}

    /**
     * Whether the token opens this container as it is now: a protection change since the approval (a new master key
     * and vault generation) ends it for that container.
     */
    public function opens(string $id, int $generation): bool
    {
        return in_array($id, $this->containers, true) && ($this->generations[$id] ?? null) === $generation;
    }

    /**
     * @return array<string, mixed> as the dashboard shows it (no key)
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'client' => $this->client,
            'project' => $this->project,
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $this->expiresAt),
            'containers' => count($this->containers),
        ];
    }
}
