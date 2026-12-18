<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Enums\LinkMode;

/**
 * A project's access to a space. Stored space-side, in space.json. It carries no key: the space opens by its own
 * protection.
 */
final readonly class SpaceLink
{
    public function __construct(
        public string $projectId,
        public LinkMode $mode,
        public string $createdAt,
    ) {}

    /**
     * @param  array{project_id: string, mode?: string, created_at?: string}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['project_id'],
            LinkMode::tryFrom((string) ($data['mode'] ?? '')) ?? LinkMode::Read,
            (string) ($data['created_at'] ?? ''),
        );
    }

    /**
     * @return array{project_id: string, mode: string, created_at: string}
     */
    public function toArray(): array
    {
        return ['project_id' => $this->projectId, 'mode' => $this->mode->value, 'created_at' => $this->createdAt];
    }

    public function withMode(LinkMode $mode): self
    {
        return new self($this->projectId, $mode, $this->createdAt);
    }
}
