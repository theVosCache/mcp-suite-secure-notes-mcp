<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Methods;

use App\SecureNotes\Actions\Containers\UnlockContainer;
use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Exceptions\DecryptionFailed;
use App\SecureNotes\Server\Access\AccessToken;
use App\SecureNotes\Server\Access\CodeBinding;
use App\SecureNotes\Server\HeldContainer;
use App\SecureNotes\Server\ServiceState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Connection;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The container TUIs (decisions 4 to 6, 16): a TUI opens one container (tui.open; one own TUI per container), unlocks
 * it in its own process and hands the master keys over sealed to the run key (unlock). The service holds them for
 * that TUI's connection: they are wiped when the TUI locks or goes away and nobody else holds them, on the idle lock,
 * or when the service ends. A space linked to the project is held by every project TUI that has it open, and by its
 * own TUI. A viewer whose container is open and unlocked has a code (the viewer code rework): an AI session given it
 * reaches that container until the viewer locks, closes or makes a new code.
 */
final readonly class TuiMethods implements Handler
{
    public const string OPENED = 'tui';

    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['tui.open', 'unlock', 'lock', 'tui.activity', 'tui.code.renew', 'tui.ai.list', 'tui.ai.drop', 'tui.calls'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'tui.open' => $this->open($call),
            'unlock' => $this->unlock($call),
            'lock' => $this->lock($call),
            'tui.activity' => $this->activity($call),
            'tui.code.renew' => $this->renew($call),
            'tui.ai.list' => $this->aiSessions($call),
            'tui.ai.drop' => $this->drop($call),
            'tui.calls' => ['calls' => $this->state->recent->of($this->openedKey($call))],
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * A TUI connection ended: it lets go of everything it held, and its container has no own TUI any more.
     */
    public function gone(Connection $connection, Service $service): void
    {
        $this->state->codes->end($connection->id, 'exited', $service);
        $opened = $connection->attributes[self::OPENED] ?? null;
        if (is_string($opened)) {
            $this->state->recent->forget($opened);
        }
        $this->state->forgetTui($connection->id);
        $this->state->release($connection->id, $service, 'tui_closed');
    }

    /**
     * @return array<string, mixed>
     */
    private function open(Call $call): array
    {
        $config = $this->state->containerOf($call);
        $opened = $call->connection->attributes[self::OPENED] ?? null;
        if ($opened !== null && $opened !== ServiceState::keyOf($config->kind->value, $config->slug)) {
            throw ServiceError::refused('This TUI already opened another container.');
        }
        // The same container again: a refresh (its linked spaces may have changed).
        $tui = $this->state->tuiOf($config);
        if ($tui !== null && $tui !== $call->connection->id) {
            throw ServiceError::refused("'{$config->name}' is already open in another TUI.");
        }
        $this->state->setTui($config, $call->connection->id);
        $call->connection->attributes[self::OPENED] = ServiceState::keyOf($config->kind->value, $config->slug);
        // A space already unlocked through a project is reused by its own TUI, without its password (decision 16).
        $this->state->addHolder($config, $call->connection->id);

        return [
            // Only the first open makes a code; a refresh never does: after a lock elsewhere the viewer asks (c).
            ...($opened === null ? $this->codeFor($call, $config) : []),
            'run_key' => base64_encode($this->state->runKey()->publicKey()),
            'container' => $this->describe($config),
            'spaces' => array_map(fn (array $linked): array => [
                ...$this->describe($linked['space']),
                'mode' => $linked['mode'],
            ], $this->linkedSpaces($config)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unlock(Call $call): array
    {
        $config = $this->opened($call);
        $seals = $call->params['seals'] ?? [];
        if (! is_array($seals)) {
            throw ServiceError::invalid("'seals' is a map of container id to seal.");
        }
        $allowed = [$config->id => $config];
        foreach ($this->linkedSpaces($config) as $linked) {
            $allowed[$linked['space']->id] = $linked['space'];
        }

        $unlocked = [];
        foreach ($seals as $id => $seal) {
            $target = $allowed[(string) $id] ?? throw ServiceError::refused('A seal for a container this TUI did not open, or that is not linked to it.');
            if (! is_string($seal)) {
                throw ServiceError::invalid('A seal is a string.');
            }
            if ($this->state->held($target) instanceof HeldContainer) {
                $this->state->addHolder($target, $call->connection->id);

                continue;
            }
            try {
                $masterKey = resolve(SealedHandover::class)->open($seal, $target, $this->state->runKey());
            } catch (DecryptionFailed) {
                throw ServiceError::invalid("The seal for '{$target->name}' does not open with this service run's key, or was made for another container.");
            }
            $session = ContainerSession::locked($target);
            resolve(UnlockContainer::class)->open($session, $masterKey, null);
            $this->state->hold($session, $call->connection->id);
            $this->state->addEligibleHolders($target);
            $unlocked[] = $target->slug;
            $call->service->emit('lock.changed', ['kind' => $target->kind->value, 'slug' => $target->slug, 'locked' => false, 'why' => 'unlock']);
            $this->state->log->write("unlocked {$target->kind->value}:{$target->slug} for a TUI.");
        }

        // A linked space already unlocked elsewhere is reused, without its password (decision 16).
        if (! $this->state->isLocked($config)) {
            foreach ($this->linkedSpaces($config) as $linked) {
                $this->state->addHolder($linked['space'], $call->connection->id);
            }
        }

        return ['unlocked' => $unlocked, ...$this->codeFor($call, $config)];
    }

    /**
     * @return array<string, mixed>
     */
    private function lock(Call $call): array
    {
        if ($call->connection->kind === 'viewer') {
            // Its code ends with the lock, also when a shared space stays unlocked for another TUI (decision 6).
            $this->state->codes->end($call->connection->id, 'locked', $call->service);
            $opened = $call->connection->attributes[self::OPENED] ?? null;
            if (is_string($opened)) {
                $this->state->recent->forget($opened);
            }

            return ['locked' => $this->state->release($call->connection->id, $call->service, 'lock')];
        }
        if (isset($call->params['kind']) || isset($call->params['slug'])) {
            $config = $this->state->containerOf($call);
            $key = ServiceState::keyOf($config->kind->value, $config->slug);

            return ['locked' => $this->state->wipe($key, $call->service, 'lock') ? [$key] : []];
        }

        return ['locked' => $this->state->wipeAll($call->service, 'lock')];
    }

    /**
     * @return array<string, mixed>
     */
    private function activity(Call $call): array
    {
        $this->state->touchHeldBy($call->connection->id);

        return ['ok' => true];
    }

    /**
     * A new code for this viewer; the old one and its sessions end (`renewed`). Refused while it is locked.
     *
     * @return array<string, mixed>
     */
    private function renew(Call $call): array
    {
        $config = $this->opened($call);
        if ($this->state->isLocked($config)) {
            throw ServiceError::refused('Unlock first: a locked viewer has no code.');
        }

        return $this->issued($call, $config);
    }

    /**
     * Who reaches this viewer's container: the AI sessions bound to its code, and those with an access token the user
     * approved for this project.
     *
     * @return array{sessions: list<array<string, mixed>>, tokens: list<array{client: string, until: string}>}
     */
    private function aiSessions(Call $call): array
    {
        $this->state->forgetExpired();
        $opened = $call->connection->attributes[self::OPENED] ?? null;
        $config = is_string($opened) ? $this->opened($call) : null;

        return [
            'sessions' => array_map(fn (CodeBinding $binding): array => $binding->describe(), $this->state->codes->bindingsOf($call->connection->id)),
            'tokens' => array_values(array_map(
                fn (AccessToken $token): array => ['client' => $token->client, 'until' => gmdate('Y-m-d\TH:i:s\Z', $token->expiresAt)],
                array_filter($this->state->tokens, fn (AccessToken $token): bool => $token->projectId === $config?->id),
            )),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function drop(Call $call): array
    {
        $this->opened($call);
        $this->state->codes->drop($call->connection->id, $call->string('id'), $call->service);

        return ['dropped' => true];
    }

    /**
     * The viewer's code, made now when its container is open and unlocked and it has none yet; answered only here,
     * to its own viewer.
     *
     * @return array{code?: string, code_id?: string}
     */
    private function codeFor(Call $call, ContainerConfig $config): array
    {
        if ($this->state->isLocked($config) || $this->state->codes->has($call->connection->id)) {
            return [];
        }

        return $this->issued($call, $config);
    }

    /**
     * @return array{code: string, code_id: string}
     */
    private function issued(Call $call, ContainerConfig $config): array
    {
        $code = $this->state->codes->issue($call->connection->id, ServiceState::keyOf($config->kind->value, $config->slug), $call->service);

        return ['code' => $code, 'code_id' => (string) $this->state->codes->idOf($call->connection->id)];
    }

    private function opened(Call $call): ContainerConfig
    {
        [$kind, $slug] = explode(':', $this->openedKey($call), 2);

        return $this->state->find(ContainerKind::from($kind), $slug)
            ?? throw ServiceError::notFound('The container this TUI opened no longer exists.');
    }

    /**
     * "kind:slug" of the container this TUI opened.
     */
    private function openedKey(Call $call): string
    {
        $key = $call->connection->attributes[self::OPENED] ?? null;

        return is_string($key) ? $key : throw ServiceError::refused('Open a container first (tui.open).');
    }

    /**
     * The spaces linked to a project, with the link's mode now. A space has none.
     *
     * @return list<array{space: ContainerConfig, mode: string}>
     */
    private function linkedSpaces(ContainerConfig $config): array
    {
        if ($config->isSpace()) {
            return [];
        }
        $linked = [];
        foreach ($this->state->store()->spaces() as $space) {
            $link = $space->linkFor($config->id);
            if ($link !== null) {
                $linked[] = ['space' => $space, 'mode' => $link->mode->value];
            }
        }

        return $linked;
    }

    /**
     * What a TUI needs to unlock a container in its own process: its plain config (wrapped keys and seals only).
     *
     * @return array<string, mixed>
     */
    private function describe(ContainerConfig $config): array
    {
        return [
            'kind' => $config->kind->value,
            'slug' => $config->slug,
            'name' => $config->name,
            'locked' => $this->state->isLocked($config),
            'config' => $config->toArray(),
        ];
    }
}
