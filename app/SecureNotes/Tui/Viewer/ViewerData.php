<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Backend;
use App\SecureNotes\Tui\ScreenData;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\StatusMessage;
use Throwable;

/**
 * What a container TUI shows: the container it opened (tui.open, one own TUI per container), and once unlocked its
 * notes index, its review, its project info, its code for an AI and the AI sessions that use it, all through the
 * service. Its backend's connection is what holds the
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

    /** @var list<array{id: string, client: string, summary: string, changes: list<array<string, mixed>>}> project info changes AIs asked for (project_info.requests) */
    public array $infoRequests = [];

    /** @var list<array{id: string, client: string, since: string, last_call: string}> the AI sessions that use this viewer's code (tui.ai.list) */
    public array $sessions = [];

    /** @var list<array{time: string, tool: string, binding: string|null, outcome: string}> the AI calls on this container (tui.calls), newest first */
    public array $calls = [];

    /** @var array<string, mixed>|null the plain keyring.json (wrapped keys only), for the lock screen of a keyring container */
    public ?array $keyring = null;

    /** Why it was locked from outside this viewer (lock.changed), until the next unlock. */
    public ?string $lockedBy = null;

    /** When it last locked but stayed open, because another viewer holds the same space, as a timestamp. */
    public float $stayedOpenAt = 0.0;

    /** Why the service did not lock it the last time it was asked; null when it did. */
    public ?string $lockProblem = null;

    /** Whether the code is hidden in the header (for a shared screen). */
    public bool $codeHidden = false;

    /** How often the AI's calls are read again: reading a note is a call too, and sends no event. */
    private const float CALLS_EVERY_SECONDS = 5.0;

    private float $lastActivity = 0.0;

    private float $callsReadAt = 0.0;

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

    /** "Project Acme", as the lock screen names it. */
    public function title(): string
    {
        return ucfirst($this->kind).' '.$this->name();
    }

    public function protection(): string
    {
        return (string) ($this->opened['container']['config']['protection'] ?? 'none');
    }

    /**
     * The container's own notes, as the index gives them.
     *
     * @return list<array<string, mixed>>
     */
    public function notes(): array
    {
        return $this->index[$this->kind]['notes'] ?? [];
    }

    /**
     * What keeps the viewer from locking itself besides a key press, as a timestamp: an AI's last call on this
     * container, and a lock that left it open (so that it locks once per idle time, not on every tick).
     */
    public function lastActivityAt(): float
    {
        return max((float) strtotime($this->calls[0]['time'] ?? '1970-01-01T00:00:00Z'), $this->stayedOpenAt);
    }

    public function tick(): bool
    {
        $loaded = parent::tick();

        return $this->readCalls() || $loaded;
    }

    public function isProject(): bool
    {
        return $this->kind === 'project';
    }

    public function isEncrypted(): bool
    {
        return $this->protection() !== 'none';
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

    /**
     * The header's right title: the code and how many AI sessions use it; nothing while there is no code.
     */
    public function codeTitle(): string
    {
        $code = $this->unlocker->code;
        if ($code === null || $this->isLocked() && $this->isEncrypted()) {
            return '';
        }

        return 'AI '.($this->codeHidden ? '•••' : $code).' · '.count($this->sessions);
    }

    public function toggleCode(): void
    {
        $this->codeHidden = ! $this->codeHidden;
        $this->message->set($this->codeHidden ? 'The code is hidden; press h to show it.' : 'The code is shown.');
    }

    /**
     * A new code: the AI sessions that used the old one lose their access.
     */
    public function renewCode(): void
    {
        try {
            $this->unlocker->renewCode();
            $this->sessions = [];
            $this->message->set('A new code: give it to an AI to let it in.');
        } catch (Throwable $exception) {
            $this->message->set($exception->getMessage(), true);
        }
        $this->dirty = true;
    }

    public function dropSession(string $id): void
    {
        $this->act('tui.ai.drop', ['id' => $id], 'That AI session was dropped: it no longer reaches this container.');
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
                $this->sessions = [];
                $this->calls = [];
                $this->lockedBy = 'connection';
                // A new service run knows nothing of the old code.
                $this->unlocker->forgetCode();
                $this->message->set('The connection to the service was lost; opening it again.', true);
            }
            $data = (array) ($event['data'] ?? []);
            $ours = ($data['kind'] ?? null) === $this->kind && ($data['slug'] ?? null) === $this->slug;
            if ($ours && $event['event'] === 'lock.changed') {
                $this->lockedBy = ($data['locked'] ?? false) ? (string) ($data['why'] ?? '') : null;
            }
            if ($ours && $event['event'] === 'info.requested') {
                $this->message->set('An AI asks to change the project info: see the Project info tab (a approves, r denies).');
            }
            if ($ours && $event['event'] === 'ai.bound') {
                $this->message->set("{$data['client']} uses this viewer's code now.");
            }
            if ($ours && $event['event'] === 'ai.unbound' && in_array($data['reason'] ?? '', ['closed', 'dropped'], true)) {
                $this->message->set("{$data['client']} no longer uses this viewer's code.");
            }
            if ($ours && $event['event'] === 'code.ended' && is_string($data['code_id'] ?? null)) {
                // Ended elsewhere (the idle lock, securenotes lock, also without a password): it is gone until the
                // viewer unlocks again or asks for a new one (c). An older code that ended changes nothing.
                $this->unlocker->forgetCode($data['code_id']);
            }
            if ($event['event'] === 'code.limited') {
                $line = 'Many wrong codes were tried: codes are refused for a minute. Make a new code if you think yours leaked.';
                $this->message->set($line, true);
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
            $this->infoRequests = [];
            $this->sessions = [];
            $this->calls = [];
            $this->keyring = $this->protection() === 'keyring' ? $this->backend->call('keyring.get')['keyring'] : null;

            return;
        }
        $this->callsReadAt = microtime(true);
        $this->sessions = $this->backend->call('tui.ai.list')['sessions'];
        $this->calls = $this->backend->call('tui.calls')['calls'];
        $this->index = $this->backend->call('notes.index');
        if ($this->isProject()) {
            $this->review = $this->backend->call('review.list')['notes'];
            $this->info = $this->backend->call('project_info.get');
            $this->infoRequests = $this->backend->call('project_info.requests')['requests'];
        }
    }

    /**
     * Reads the AI sessions and their calls again every few seconds while it is open.
     */
    private function readCalls(): bool
    {
        if ($this->isLocked() || $this->dirty || microtime(true) - $this->callsReadAt < self::CALLS_EVERY_SECONDS) {
            return false;
        }
        $this->callsReadAt = microtime(true);
        try {
            $sessions = $this->backend->call('tui.ai.list')['sessions'];
            $calls = $this->backend->call('tui.calls')['calls'];
        } catch (Throwable) {
            // The next event or load says what is wrong.
            return false;
        }
        if ($sessions === $this->sessions && $calls === $this->calls) {
            return false;
        }
        $this->sessions = $sessions;
        $this->calls = $calls;
        $this->version++;

        return true;
    }
}
