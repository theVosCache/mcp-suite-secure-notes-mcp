<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

/**
 * A request for access an AI made (decision 9): kept in the service's memory until the user approves or denies it in
 * the dashboard, 15 minutes pass, or the MCP connection that asked goes away. Holds the public half of a key pair the
 * MCP process made; the secret half never leaves that process.
 */
final readonly class AccessRequest
{
    public const int LIFETIME = 900;

    public function __construct(
        public string $id,
        public string $code,
        public int $connection,
        public string $client,
        public string $projectId,
        public string $project,
        public AccessDuration $duration,
        public string $reason,
        public string $publicKey,
        public int $createdAt,
    ) {}

    /**
     * @return array<string, mixed> as the dashboard shows it (no key)
     */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'client' => $this->client,
            'project' => $this->project,
            'duration' => $this->duration->value,
            'duration_label' => $this->duration->label(),
            'reason' => $this->reason,
            'requested_at' => gmdate('Y-m-d\TH:i:s\Z', $this->createdAt),
            // The public half only: the dashboard seals the master keys to it.
            'public_key' => base64_encode($this->publicKey),
        ];
    }
}
