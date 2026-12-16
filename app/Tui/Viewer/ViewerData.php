<?php

declare(strict_types=1);

namespace App\Tui\Viewer;

use App\Client\Unlocker;
use App\Tui\ApiBackend;
use App\Tui\Backend;
use App\Tui\ScreenData;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\StatusMessage;
use Throwable;

/**
 * What a container TUI shows: the container it opened (tui.open, one own TUI per container), and once unlocked its
 * notes index, its review and its project info, all through the service. Its backend's connection is what holds the
 * container's key in the service: when the TUI quits, the service locks the container (unless another TUI holds a
 * shared space).
 */
final class ViewerData extends ScreenData
{
    public readonly Unlocker $unlocker;

    /** @var array<string, mixed> the tui.open answer: container, spaces, run key */
    public array $opened = [];

    /** @var array<string, mixed> notes.index */
    public array $index = [];

    /** @var list<array<string, mixed>> review.list */
    public array $review = [];

    /** @var array<string, mixed> project_info.get */
    public array $info = [];

    /** @var list<string> AI calls that waited for an unlock, newest first */
    public array $held = [];

    private float $lastActivity = 0.0;

    public function __construct(Backend $backend, public readonly string $kind, public readonly string $slug, StatusMessage $message = new StatusMessage, private readonly Notifier $notifier = new Notifier)
    {
        parent::__construct($backend, $message);
        $this->unlocker = new Unlocker($backend);
    }

    /**
     * Opens the container in the service; refused when another TUI already has it open.
     */
    public function open(): void
    {
        $this->opened = $this->unlocker->open($this->kind, $this->slug);
        $this->tick();
    }

    public function name(): string
    {
        return (string) ($this->opened['container']['name'] ?? $this->slug);
    }

    public function isProject(): bool
    {
        return $this->kind === 'project';
    }

    public function isEncrypted(): bool
    {
        return ($this->opened['container']['config']['protection'] ?? 'none') !== 'none';
    }

    public function isLocked(): bool
    {
        return (bool) ($this->opened['container']['locked'] ?? true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function spaces(): array
    {
        return $this->opened['spaces'] ?? [];
    }

    public function activity(): void
    {
        if (microtime(true) - $this->lastActivity < 30.0 || $this->isLocked()) {
            return;
        }
        $this->lastActivity = microtime(true);
        try {
            $this->backend->call('tui.activity');
        } catch (Throwable) {
            // The next tick says the service is gone.
        }
    }

    protected function onEvents(array $events): void
    {
        foreach ($events as $event) {
            if ($event['event'] === ApiBackend::CONNECTION_LOST) {
                // Whatever was unlocked may be gone: show nothing protected until the service says again (the next
                // load opens the container on the new connection).
                $this->opened['container']['locked'] = true;
                $this->index = [];
                $this->review = [];
                $this->info = [];
                $this->message->set('The connection to the service was lost; opening it again.', true);
            }
            if ($event['event'] === 'call.held') {
                $data = $event['data'];
                $line = "{$data['client']} waits on {$data['kind']} {$data['slug']} ({$data['method']}): unlock it to let it in.";
                array_unshift($this->held, date('H:i').' '.$line);
                $this->held = array_slice($this->held, 0, 20);
                $this->message->set($line);
                $this->notifier->notify($line);
            }
        }
        $this->dirty = true;
    }

    protected function load(): void
    {
        $this->opened = $this->unlocker->refresh();
        if ($this->isLocked()) {
            $this->index = [];
            $this->review = [];
            $this->info = [];

            return;
        }
        $this->index = $this->backend->call('notes.index');
        if ($this->isProject()) {
            $this->review = $this->backend->call('review.list')['notes'];
            $this->info = $this->backend->call('project_info.get');
        }
    }
}
