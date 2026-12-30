<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Client\ProtectionChange;
use App\SecureNotes\Client\Unlocker;
use App\SecureNotes\Enums\Protection;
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

    /** @var list<array{client: string, until: string}> the access tokens for this project (tui.ai.list) */
    public array $tokens = [];

    /** @var array<string, string> the client name of every AI session seen, by id: its calls outlive it */
    public array $clients = [];

    /** @var list<string> a space's linked projects, such as "Acme (write)" */
    public array $linkedProjects = [];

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

    /**
     * A protection change whose answer got lost with the connection, until the viewer is open again: the lock screen
     * says what became of it.
     *
     * @var array{target: Protection, encryption: array<string, mixed>|null}|null
     */
    public ?array $unsureChange = null;

    /** How often the connection to the service was lost. */
    public int $connectionsLost = 0;

    /** Whether the code is hidden in the header (for a shared screen). */
    public bool $codeHidden = false;

    /** How often the AI's calls are read again: reading a note is a call too, and sends no event. */
    private const float CALLS_EVERY_SECONDS = 5.0;

    private float $lastActivity = 0.0;

    /** Whether the code went with a lost connection: the service gives a connection its code only once. */
    private bool $codeLost = false;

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
        $this->loadNow();
    }

    public function name(): string
    {
        return (string) ($this->opened['container']['name'] ?? $this->slug);
    }

    /** "Project Acme", as the screen and its lock screen are titled. */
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
     * A note's line in the index, of the container itself or of a linked space.
     *
     * @return array<string, mixed>|null
     */
    public function entry(string $id, ?string $space = null): ?array
    {
        $notes = $space === null ? $this->notes() : $this->spaceNotes($space);
        foreach ($notes as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * An unlocked linked space's notes, as the index gives them.
     *
     * @return list<array<string, mixed>>
     */
    public function spaceNotes(string $slug): array
    {
        foreach ($this->index['spaces'] ?? [] as $space) {
            if ($space['slug'] === $slug) {
                return $space['notes'] ?? [];
            }
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null a linked space, as tui.open gives it
     */
    public function space(string $slug): ?array
    {
        foreach ($this->spaces() as $space) {
            if ($space['slug'] === $slug) {
                return $space;
            }
        }

        return null;
    }

    /**
     * Saves project info the user typed here. The service saves only what it previewed, so the preview is confirmed in
     * one go.
     *
     * @param  array<string, mixed>  $values  by field key
     */
    public function saveInfo(array $values): void
    {
        $preview = $this->backend->call('project_info.update', ['values' => $values]);
        $this->backend->call('project_info.update', ['values' => $values, 'confirmation' => $preview['confirmation']]);
        $this->reload();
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

    /**
     * Whether the change in doubt was made, as the service last told; null when it has not answered since.
     */
    public function isChangeMade(): ?bool
    {
        if ($this->unsureChange === null || $this->problem !== null) {
            return null;
        }

        return ProtectionChange::isMade($this->opened['container']['config'], $this->unsureChange['target'], $this->unsureChange['encryption']);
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
                $this->hide();
                foreach ($this->spaces() as $space) {
                    $this->hideSpace((string) $space['slug']);
                }
                $this->lockedBy = 'connection';
                // A new service run knows nothing of the old code.
                $this->unlocker->forgetCode();
                $this->codeLost = true;
                $this->connectionsLost++;
                $this->message->set('The connection to the service was lost; opening it again.', true);
            }
            $data = (array) ($event['data'] ?? []);
            $ours = ($data['kind'] ?? null) === $this->kind && ($data['slug'] ?? null) === $this->slug;
            if ($ours && $event['event'] === 'lock.changed') {
                $this->lockedBy = ($data['locked'] ?? false) ? (string) ($data['why'] ?? '') : null;
                if ($data['locked'] ?? false) {
                    // Also the last a stopping service says: after it, nothing may answer any more.
                    $this->hide();
                }
            }
            if ($event['event'] === 'lock.changed' && ($data['kind'] ?? null) === 'space' && ($data['locked'] ?? false)) {
                $this->hideSpace((string) ($data['slug'] ?? ''));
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

    /**
     * Takes everything protected off the screen, before the service is asked anything.
     */
    private function hide(): void
    {
        // Only what was there to hide is drawn first: a service that stays away says so on every try.
        $this->drawFirst = $this->drawFirst || ! $this->isLocked() || $this->index !== [];
        $this->opened['container']['locked'] = true;
        $this->index = [];
        $this->review = [];
        $this->info = [];
        $this->infoRequests = [];
        $this->sessions = [];
        $this->tokens = [];
        $this->calls = [];
    }

    /**
     * A linked space that was locked: its open notes close. One without a password never locks.
     */
    private function hideSpace(string $slug): void
    {
        foreach ($this->spaces() as $i => $space) {
            if ($space['slug'] === $slug && ! $space['locked'] && ($space['config']['protection'] ?? 'none') !== 'none') {
                $this->opened['spaces'][$i]['locked'] = true;
                $this->drawFirst = true;
            }
        }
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
            $this->tokens = [];
            $this->calls = [];
            $this->keyring = $this->protection() === 'keyring' ? $this->backend->call('keyring.get')['keyring'] : null;
            $this->codeLost = false;

            return;
        }
        if ($this->codeLost && $this->unlocker->code === null) {
            $this->unlocker->renewCode();
        }
        $this->codeLost = false;
        if ($this->unsureChange !== null) {
            $label = $this->unsureChange['target']->label();
            $this->message->set(ProtectionChange::isMade($this->opened['container']['config'], $this->unsureChange['target'], $this->unsureChange['encryption']) ? "The protection was changed to: {$label}." : "The protection was not changed to: {$label}.");
            $this->unsureChange = null;
        }
        $this->callsReadAt = microtime(true);
        $this->take($this->backend->call('tui.ai.list'));
        $this->calls = $this->backend->call('tui.calls')['calls'];
        $this->index = $this->backend->call('notes.index');
        if ($this->isProject()) {
            $this->review = $this->backend->call('review.list')['notes'];
            $this->info = $this->backend->call('project_info.get');
            $this->infoRequests = $this->backend->call('project_info.requests')['requests'];
        } else {
            $this->linkedProjects = $this->projectsOf($this->backend->call('container.list')['containers']);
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
            $ai = $this->backend->call('tui.ai.list');
            $calls = $this->backend->call('tui.calls')['calls'];
        } catch (Throwable) {
            // The next event or load says what is wrong.
            return false;
        }
        if ($ai === ['sessions' => $this->sessions, 'tokens' => $this->tokens] && $calls === $this->calls) {
            return false;
        }
        $this->take($ai);
        $this->calls = $calls;
        $this->version++;

        return true;
    }

    /**
     * @param  array<string, mixed>  $ai  tui.ai.list
     */
    private function take(array $ai): void
    {
        $this->sessions = $ai['sessions'];
        $this->tokens = $ai['tokens'];
        foreach ($this->sessions as $session) {
            $this->clients[$session['id']] = $session['client'];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $containers  container.list
     * @return list<string>
     */
    private function projectsOf(array $containers): array
    {
        $names = [];
        $links = [];
        foreach ($containers as $container) {
            if ($container['kind'] === 'project') {
                $names[$container['slug']] = $container['name'];
            } elseif ($container['slug'] === $this->slug) {
                $links = $container['links'] ?? [];
            }
        }

        return array_values(array_map(fn (array $link): string => ($names[$link['project']] ?? $link['project'])." ({$link['mode']})", $links));
    }
}
