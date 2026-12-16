<?php

declare(strict_types=1);

namespace App\Service;

use App\Actions\Containers\OpenContainer;
use App\Containers\ContainerSession;
use App\Containers\ContainerStore;
use App\Crypto\CryptoService;
use App\Data\ContainerConfig;
use App\Enums\ContainerKind;
use App\Handover\RunKey;
use App\Support\CallLog;
use App\Support\ServiceLog;
use Closure;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Deferred;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * What the service holds: its run key, the unlocked containers with their holders, which TUI is the own TUI of which
 * container, and the calls waiting on a locked container. Only the service process makes one; every client goes
 * through the service API.
 */
final class ServiceState
{
    private ?RunKey $runKey = null;

    /** @var array<string, HeldContainer> unlocked containers by "kind:slug" */
    private array $held = [];

    /** @var array<string, int> the own TUI of a container: "kind:slug" => connection id */
    private array $tuis = [];

    /** @var array<int, array{deferred: Deferred, targets: list<array{kind: ContainerKind, slug: string}>, run: Closure(): void}> calls waiting for an unlock */
    private array $waiting = [];

    private int $nextWaiting = 0;

    /** @var list<string> problems found at start, shown in status */
    public array $problems = [];

    /** @var Closure(): int the clock, in seconds (tests set their own) */
    public Closure $now;

    public function __construct(
        public readonly string $home,
        public readonly ServiceLog $log,
        public readonly CallLog $calls,
        public readonly CryptoService $crypto,
        public readonly int $idleSeconds,
        public readonly int $waitSeconds,
    ) {
        $this->now = static fn (): int => time();
    }

    public static function keyOf(string $kind, string $slug): string
    {
        return "{$kind}:{$slug}";
    }

    public function runKey(): RunKey
    {
        return $this->runKey ??= RunKey::generate($this->crypto);
    }

    public function store(): ContainerStore
    {
        return resolve(ContainerStore::class);
    }

    /**
     * The container a call names with `kind` and `slug`; not_found when there is none.
     */
    public function containerOf(Call $call, string $kindParam = 'kind', string $slugParam = 'slug'): ContainerConfig
    {
        $kind = ContainerKind::tryFrom($call->string($kindParam)) ?? throw ServiceError::invalid("'{$kindParam}' is project or space.");

        return $this->store()->find($call->string($slugParam), $kind)
            ?? throw ServiceError::notFound("There is no {$kind->value} '{$call->string($slugParam)}'.");
    }

    public function find(ContainerKind $kind, string $slug): ?ContainerConfig
    {
        return $this->store()->find($slug, $kind);
    }

    public function held(ContainerConfig $config): ?HeldContainer
    {
        return $this->held[self::keyOf($config->kind->value, $config->slug)] ?? null;
    }

    /**
     * @return array<string, HeldContainer>
     */
    public function allHeld(): array
    {
        return $this->held;
    }

    public function isLocked(ContainerConfig $config): bool
    {
        return $config->isEncrypted() && ! $this->held($config) instanceof HeldContainer;
    }

    /**
     * Start holding an unlocked session for a TUI connection, or add the TUI as a holder of one already held.
     */
    public function hold(ContainerSession $session, int $connection): HeldContainer
    {
        $key = self::keyOf($session->config()->kind->value, $session->config()->slug);
        if (isset($this->held[$key]) && $this->held[$key]->session !== $session) {
            $session->close();
        }
        $this->held[$key] ??= new HeldContainer($session, ($this->now)());
        $this->held[$key]->holders[$connection] = true;

        return $this->held[$key];
    }

    /**
     * A space that just became unlocked is held by every open TUI that may use it: its own TUI, and the TUI of each
     * linked project that is unlocked (decision 16), whatever order they were opened in.
     */
    public function addEligibleHolders(ContainerConfig $space): void
    {
        if (! $space->isSpace()) {
            return;
        }
        $own = $this->tuiOf($space);
        if ($own !== null) {
            $this->addHolder($space, $own);
        }
        foreach ($this->store()->all() as $project) {
            $tui = $this->tuiOf($project);
            if ($tui !== null && $space->linkFor($project->id) !== null && ! $this->isLocked($project)) {
                $this->addHolder($space, $tui);
            }
        }
    }

    public function addHolder(ContainerConfig $config, int $connection): void
    {
        $held = $this->held($config);
        if ($held instanceof HeldContainer) {
            $held->holders[$connection] = true;
        }
    }

    /**
     * A TUI lets go of what it holds; a container nobody holds any more is wiped.
     *
     * @return list<string> "kind:slug" of what was wiped
     */
    public function release(int $connection, Service $service, string $why): array
    {
        $wiped = [];
        foreach ($this->held as $key => $held) {
            if (! isset($held->holders[$connection])) {
                continue;
            }
            unset($held->holders[$connection]);
            if ($held->holders === []) {
                $this->wipe($key, $service, $why);
                $wiped[] = $key;
            }
        }

        return $wiped;
    }

    /**
     * Wipe one held container whoever holds it.
     */
    public function wipe(string $key, Service $service, string $why): bool
    {
        $held = $this->held[$key] ?? null;
        if ($held === null) {
            return false;
        }
        $held->session->close();
        unset($this->held[$key]);
        [$kind, $slug] = explode(':', $key, 2);
        $service->emit('lock.changed', ['kind' => $kind, 'slug' => $slug, 'locked' => true, 'why' => $why]);
        $this->log->write("locked {$key} ({$why}).");

        return true;
    }

    /**
     * @return list<string> "kind:slug" of what was wiped
     */
    public function wipeAll(Service $service, string $why): array
    {
        $wiped = [];
        foreach (array_keys($this->held) as $key) {
            $this->wipe($key, $service, $why);
            $wiped[] = $key;
        }

        return $wiped;
    }

    public function touch(ContainerConfig $config): void
    {
        $held = $this->held($config);
        if ($held instanceof HeldContainer) {
            $held->lastActive = ($this->now)();
        }
    }

    public function touchHeldBy(int $connection): void
    {
        foreach ($this->held as $held) {
            if (isset($held->holders[$connection])) {
                $held->lastActive = ($this->now)();
            }
        }
    }

    /**
     * Lock what was idle for longer than the idle time (0 is off).
     *
     * @return list<string>
     */
    public function lockIdle(Service $service): array
    {
        if ($this->idleSeconds <= 0) {
            return [];
        }
        $wiped = [];
        foreach ($this->held as $key => $held) {
            if (($this->now)() - $held->lastActive >= $this->idleSeconds) {
                $this->wipe($key, $service, 'idle');
                $wiped[] = $key;
            }
        }

        return $wiped;
    }

    public function tuiOf(ContainerConfig $config): ?int
    {
        return $this->tuis[self::keyOf($config->kind->value, $config->slug)] ?? null;
    }

    public function setTui(ContainerConfig $config, int $connection): void
    {
        $this->tuis[self::keyOf($config->kind->value, $config->slug)] = $connection;
    }

    public function forgetTui(int $connection): void
    {
        $this->tuis = array_filter($this->tuis, fn (int $id): bool => $id !== $connection);
    }

    /**
     * Whether a TUI is open that could unlock this container: its own TUI, or for a space the TUI of a project it is
     * linked to.
     */
    public function canBeUnlocked(ContainerConfig $config): bool
    {
        if ($this->tuiOf($config) !== null) {
            return true;
        }
        if (! $config->isSpace()) {
            return false;
        }
        foreach ($config->links as $link) {
            foreach ($this->store()->all() as $project) {
                if ($project->id === $link->projectId && $this->tuiOf($project) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Run work on unlocked containers: the base (whose session the work gets) and, for a call through a project on a
     * linked space, that space too. Now when all are plain or held; held for up to the wait time while a TUI that can
     * unlock each locked one is open (event call.held); else refused with `locked`. Every container the work uses is
     * touched (idle lock), and AI calls are written to the call log with the container they worked on.
     *
     * @param  Closure(ContainerSession): array<string, mixed>  $work
     * @param  ContainerConfig|null  $space  a linked space of $base the call works on
     * @return array<string, mixed>|Deferred
     */
    public function whenUnlocked(Call $call, ContainerConfig $base, Closure $work, ?ContainerConfig $space = null): array|Deferred
    {
        $configs = $space instanceof ContainerConfig ? [$base, $space] : [$base];
        $target = $space ?? $base;
        $run = function () use ($call, $configs, $base, $target, $work): array {
            $held = $this->held($base);
            $session = $held instanceof HeldContainer ? $held->session : resolve(OpenContainer::class)->execute($base);
            foreach ($configs as $config) {
                $this->touch($config);
            }
            try {
                $result = $work($session);
                $this->logCall($call, $target, true);

                return $result;
            } catch (ServiceError $error) {
                $this->logCall($call, $target, false);

                throw $error;
            }
        };

        $locked = array_values(array_filter($configs, $this->isLocked(...)));
        if ($locked === []) {
            return $run();
        }
        foreach ($locked as $config) {
            if (! $this->canBeUnlocked($config) || $this->waitSeconds <= 0) {
                $this->logCall($call, $target, false);

                throw $this->lockedError($config);
            }
        }

        $deferred = new Deferred;
        $id = ++$this->nextWaiting;
        $this->waiting[$id] = [
            'deferred' => $deferred,
            'targets' => array_map(fn (ContainerConfig $config): array => ['kind' => $config->kind, 'slug' => $config->slug], $configs),
            'run' => function () use ($deferred, $run): void {
                try {
                    $deferred->resolve($run());
                } catch (ServiceError $error) {
                    $deferred->reject($error);
                }
            },
        ];
        $first = $locked[0];
        $cancel = $call->service->timers()->after((float) $this->waitSeconds, function () use ($deferred, $first, $target, $call): void {
            $this->logCall($call, $target, false);
            $deferred->reject($this->lockedError($first));
        });
        $deferred->onCancel($cancel);
        // Answered, timed out, or the client went away: the waiting call and its closures are let go at once.
        $deferred->onCancel(function () use ($id): void {
            unset($this->waiting[$id]);
        });
        $call->service->emit('call.held', [
            'kind' => $first->kind->value,
            'slug' => $first->slug,
            'client' => (string) $call->connection->name,
            'method' => $call->method,
        ]);

        return $deferred;
    }

    /**
     * Run the calls whose containers are all unlocked now.
     */
    public function resumeWaiting(): void
    {
        foreach ($this->waiting as $waiting) {
            if ($waiting['deferred']->isDone()) {
                continue;
            }
            foreach ($waiting['targets'] as $target) {
                $config = $this->find($target['kind'], $target['slug']);
                if (! $config instanceof ContainerConfig || $this->isLocked($config)) {
                    continue 2;
                }
            }
            ($waiting['run'])();
        }
    }

    /**
     * Answer every waiting call with `locked` (the service ends).
     */
    public function refuseWaiting(): void
    {
        foreach ($this->waiting as $waiting) {
            $waiting['deferred']->reject(new ServiceError('locked', 'The service is stopping; everything is locked.'));
        }
        $this->waiting = [];
    }

    /**
     * How many calls are kept waiting (entries, done or not; done ones are removed at once).
     */
    public function waitingEntries(): int
    {
        return count($this->waiting);
    }

    public function waitingCount(): int
    {
        return count(array_filter($this->waiting, fn (array $waiting): bool => ! $waiting['deferred']->isDone()));
    }

    public function lockedError(ContainerConfig $config): ServiceError
    {
        return new ServiceError('locked', "The {$config->kind->value} '{$config->name}' is locked: ask the user to open it in its TUI (securenotes {$config->kind->value} {$config->slug}) and unlock it.");
    }

    private function logCall(Call $call, ContainerConfig $config, bool $ok): void
    {
        if ($call->connection->kind === 'mcp') {
            $this->calls->write((string) $call->connection->name, $call->method, self::keyOf($config->kind->value, $config->slug), $ok);
        }
    }

    public function shutdown(Service $service): void
    {
        $this->refuseWaiting();
        $this->wipeAll($service, 'stopping');
        $this->runKey?->wipe();
    }
}
