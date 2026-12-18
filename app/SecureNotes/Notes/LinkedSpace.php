<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Enums\LinkMode;

/**
 * A space as a project reaches it: its link's mode now, and its session when it is unlocked (null while locked).
 * Built by the service for one call; it holds no key of its own.
 */
final readonly class LinkedSpace
{
    public function __construct(
        public string $slug,
        public string $name,
        public LinkMode $mode,
        public ?ContainerSession $session,
    ) {}

    public function isLocked(): bool
    {
        return ! $this->session instanceof ContainerSession || $this->session->isLocked();
    }
}
