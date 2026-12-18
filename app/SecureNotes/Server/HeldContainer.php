<?php

declare(strict_types=1);

namespace App\SecureNotes\Server;

use App\SecureNotes\Containers\ContainerSession;

/**
 * An unlocked container in the service: its session (with the master key) and the TUI connections that hold it. A
 * space shared by several projects is held by every TUI that has it open; its key is wiped when the last hold goes,
 * on its idle lock, on a `lock` from the CLI, or when the service ends.
 */
final class HeldContainer
{
    /** @var array<int, true> connection ids of the TUIs that hold it */
    public array $holders = [];

    public function __construct(public readonly ContainerSession $session, public int $lastActive) {}

    public function key(): string
    {
        return ServiceState::keyOf($this->session->config()->kind->value, $this->session->config()->slug);
    }
}
