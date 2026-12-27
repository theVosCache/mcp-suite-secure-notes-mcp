<?php

declare(strict_types=1);

namespace App\SecureNotes\Server;

use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Handover\RunKey;
use App\SecureNotes\Crypto\Vault\ReadOnlyVault;
use App\SecureNotes\Crypto\Vault\VaultFactory;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Data\KeyringSeal;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Server\Access\AccessRequest;
use App\SecureNotes\Server\Access\AccessToken;
use App\SecureNotes\Server\Access\CodeBinding;
use App\SecureNotes\Server\Access\ViewerCodes;
use App\SecureNotes\Server\Logs\CallLog;
use App\SecureNotes\Server\Logs\RecentCalls;
use App\SecureNotes\Server\Logs\ServiceLog;
use App\SecureNotes\Server\Methods\KeyringMethods;
use Closure;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * What the service holds: its run key, the unlocked containers with their holders, which TUI is the own TUI of which
 * container, the viewer codes with the AI sessions bound to them, and the access tokens. Only the service process
 * makes one; every client goes through the service API.
 */
final class ServiceState
{
    private ?RunKey $runKey = null;

    /** @var array<string, HeldContainer> unlocked containers by "kind:slug" */
    private array $held = [];

    /** @var array<string, int> the own TUI of a container: "kind:slug" => connection id */
    private array $tuis = [];

    /** @var array<string, AccessRequest> requests for access waiting for the user, by id */
    public array $requests = [];

    /** @var array<string, AccessToken> approved access tokens, by id */
    public array $tokens = [];

    /** @var array<string, ContainerSession> sessions opened for one call with an access token's keys, by "kind:slug" */
    private array $callSessions = [];

    /** @var list<string> problems found at start, shown in status */
    public array $problems = [];

    /** @var Closure(): int the clock, in seconds (tests set their own) */
    public Closure $now;

    public readonly ViewerCodes $codes;

    /** The AI calls per container, for its own viewer (tui.calls). */
    public readonly RecentCalls $recent;

    /** The keyring public key (raw) a client checked against the keyring's secret in this run; new keyring containers are sealed only to it. */
    public ?string $verifiedKeyringKey = null;

    public function __construct(
        public readonly string $home,
        public readonly ServiceLog $log,
        public readonly CallLog $calls,
        public readonly CryptoService $crypto,
        public readonly int $idleSeconds,
    ) {
        $this->now = static fn (): int => time();
        $this->codes = new ViewerCodes(fn (): int => ($this->now)());
        $this->recent = new RecentCalls;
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

    /**
     * The unlocked session of a container: held for a TUI, or opened for the current call with an access token.
     */
    public function sessionOf(ContainerConfig $config): ?ContainerSession
    {
        $held = $this->held($config);

        return $held instanceof HeldContainer ? $held->session : ($this->callSessions[self::keyOf($config->kind->value, $config->slug)] ?? null);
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
        // A viewer whose container is locked has no code any more (decision 6), also a container without a password,
        // which has no key to wipe.
        $this->codes->endFor($key, $why === 'stopping' ? 'stopped' : 'locked', $service);
        $this->recent->forget($key);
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
        $this->codes->endAll($why === 'stopping' ? 'stopped' : 'locked', $service);
        $this->recent->clear();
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
     * Run work on unlocked containers: the base (whose session the work gets) and, for a call through a project on a
     * linked space, that space too. An AI (`mcp`) works only through its access token or its binding to the viewer of
     * the base (the viewer code rework); a call never waits for an unlock (decision 12): a locked container answers
     * `locked` at once. Every container the work uses is touched (idle lock), and AI calls are written to the call log
     * with the container they worked on.
     *
     * @param  Closure(ContainerSession): array<string, mixed>  $work
     * @param  ContainerConfig|null  $space  a linked space of $base the call works on
     * @return array<string, mixed>
     */
    public function whenUnlocked(Call $call, ContainerConfig $base, Closure $work, ?ContainerConfig $space = null): array
    {
        $configs = $space instanceof ContainerConfig ? [$base, $space] : [$base];
        $target = $space ?? $base;
        $token = $this->accessTokenFor($call, $base);
        if ($token instanceof AccessToken) {
            return $this->runWithAccess($call, $token, $configs, $base, $target, $work);
        }
        $binding = null;
        if ($call->connection->kind === 'mcp') {
            $binding = $this->codes->bindingOf($call->connection->id);
            if (! $binding instanceof CodeBinding || $binding->target !== self::keyOf($base->kind->value, $base->slug)) {
                $this->logCall($call, $configs, 'code_needed');

                throw new ServiceError('code_needed', "Reaching '{$base->name}' needs the code its viewer shows at the top right: ask the user for it.");
            }
            $binding->lastCall = ($this->now)();
        }
        foreach ($configs as $config) {
            if ($this->isLocked($config)) {
                $this->logCall($call, $configs, 'locked', $binding);

                throw $this->lockedError($config);
            }
        }
        $held = $this->held($base);
        $session = $held instanceof HeldContainer ? $held->session : resolve(OpenContainer::class)->execute($base);
        foreach ($configs as $config) {
            $this->touch($config);
        }
        try {
            $result = $work($session);
            $this->logCall($call, $configs, 'ok', $binding);

            return $result;
        } catch (Throwable $error) {
            $this->logCall($call, $configs, $error instanceof ServiceError ? $error->errorCode : ServiceError::INTERNAL, $binding);

            throw $error;
        }
    }

    /**
     * Whether this connection holds a valid access token for the project.
     */
    public function hasToken(int $connection, string $projectId): bool
    {
        $this->forgetExpired();
        foreach ($this->tokens as $token) {
            if ($token->connection === $connection && $token->projectId === $projectId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Seal a new master key to the keyring public key a client checked this run (keyring.verified), and to nothing
     * else: refused when keyring.json no longer holds that key. The seal uses exactly the checked key and the keyring id
     * read in the same snapshot.
     */
    public function sealToCheckedKeyring(string $masterKey): KeyringSeal
    {
        $current = KeyringMethods::current()['keyring'];
        $keyring = is_array($current) ? KeyringConfig::fromArray($current) : null;
        $public = $keyring?->keypair->publicKey();
        throw_if(! $keyring instanceof KeyringConfig || $public === null || $this->verifiedKeyringKey === null || ! hash_equals($this->verifiedKeyringKey, $public), ServiceError::class, 'keyring_unverified', 'Unlock the keyring first (in the dashboard, a viewer, or when the command asks), so its public key is checked before a new key is sealed to it.');

        return new KeyringSeal($keyring->id, base64_encode($this->crypto->seal($masterKey, $this->verifiedKeyringKey)));
    }

    /**
     * Whether a client checked the keyring public key that keyring.json holds now.
     */
    public function keyringChecked(): bool
    {
        $current = KeyringMethods::current()['keyring'];
        $public = is_array($current) ? KeyringConfig::fromArray($current)->keypair->publicKey() : null;

        return $public !== null && $this->verifiedKeyringKey !== null && hash_equals($this->verifiedKeyringKey, $public);
    }

    public function lockedError(ContainerConfig $config): ServiceError
    {
        return new ServiceError('locked', "The {$config->kind->value} '{$config->name}' is locked: ask the user to open it in its viewer (securenotes {$config->kind->value} {$config->slug}) and unlock it.");
    }

    /**
     * Writes an AI's call to the lasting call log (for the container it worked on) and to the recent calls of every
     * container it used whose own viewer is open and unlocked: a call through a project on a linked space shows in the
     * viewers of both. Nothing is kept for a container nobody looks at, so nothing outlives its viewer.
     *
     * @param  non-empty-list<ContainerConfig>  $configs  the project or space picked, then the linked space worked on
     * @param  string  $outcome  `ok`, or the error's code
     */
    private function logCall(Call $call, array $configs, string $outcome, CodeBinding|AccessToken|null $access = null): void
    {
        if ($call->connection->kind !== 'mcp') {
            return;
        }
        $target = $configs[count($configs) - 1];
        $this->calls->write((string) $call->connection->name, $call->method, self::keyOf($target->kind->value, $target->slug), $outcome === 'ok', $access?->id);
        foreach ($configs as $config) {
            $viewer = $this->tuiOf($config);
            // A locked viewer has no code, also when another viewer keeps its shared space open.
            if ($viewer !== null && $this->codes->has($viewer) && ! $this->isLocked($config)) {
                $this->recent->add(self::keyOf($config->kind->value, $config->slug), ($this->now)(), $call->method, $access instanceof CodeBinding ? $access->id : null, $outcome);
            }
        }
    }

    /**
     * The access token an `mcp` call brings keys for (decision 9): its connection's token for this project, not
     * expired. Null when the call brings no keys. A call with keys but no valid token is refused.
     */
    private function accessTokenFor(Call $call, ContainerConfig $base): ?AccessToken
    {
        $keys = $call->params['access_keys'] ?? null;
        if ($call->connection->kind !== 'mcp' || ! is_array($keys) || $keys === []) {
            return null;
        }
        $this->forgetExpired();
        foreach ($this->tokens as $token) {
            if ($token->connection === $call->connection->id && $token->projectId === $base->id) {
                return $token;
            }
        }

        $this->logCall($call, [$base], 'refused');

        throw ServiceError::refused('Your access token for this project has ended, was revoked, was never approved, or no longer opens it because its protection changed: ask the user for a new access token.');
    }

    /**
     * Run a call with the keys its MCP process sent: for each container the token opens and that is locked, a session
     * for this call only (the project read-only, a space by its link's mode now), wiped when the call ends. A
     * container a TUI holds is used as it is.
     *
     * @param  non-empty-list<ContainerConfig>  $configs
     * @param  Closure(ContainerSession): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    private function runWithAccess(Call $call, AccessToken $token, array $configs, ContainerConfig $base, ContainerConfig $target, Closure $work): array
    {
        /** @var array<string, mixed> $keys */
        $keys = $call->params['access_keys'];
        $opened = [];
        try {
            // Only what the call uses: the base and its target space; the index reads every linked space.
            $needed = $call->method === 'notes.index' ? [$base, ...$this->linkedSpacesOf($base)] : $configs;
            foreach ($needed as $config) {
                $raw = $keys[$config->id] ?? null;
                if (! is_string($raw) || $this->held($config) instanceof HeldContainer || ! $config->isEncrypted()) {
                    continue;
                }
                if (! $token->opens($config->id, $config->vaultGeneration)) {
                    // Approved for another vault generation (a protection change made a new key since): it stays
                    // shut. A space the index only reads shows as locked; the project or the call's own target refuses.
                    if ($config !== $base && $config !== $target) {
                        continue;
                    }
                    $this->logCall($call, $configs, 'refused', $token);

                    throw ServiceError::refused("Your access token no longer opens '{$config->name}' (its protection changed): ask the user for a new access token.");
                }
                $key = base64_decode($raw, true);
                if ($key === false || ! $this->keyOpens($config, $key)) {
                    $this->logCall($call, $configs, 'refused', $token);

                    throw ServiceError::refused("The key sent for '{$config->name}' does not open it: ask the user for a new access token.");
                }
                $vault = resolve(VaultFactory::class)->open($config, $key);
                $link = $config->isSpace() ? $config->linkFor($base->id) : null;
                if (! $config->isSpace() || $link === null || ! $link->mode->allowsWrite()) {
                    $vault = new ReadOnlyVault($vault, $config->isSpace()
                        ? "The project may only read the space '{$config->name}'."
                        : "The project's own notes and info are never written with an access token: ask the user to open the project in its TUI.");
                }
                $session = new ContainerSession($config, $vault, $key);
                $this->callSessions[self::keyOf($config->kind->value, $config->slug)] = $session;
                $opened[] = $session;
                $this->crypto->wipe($key);
            }
            foreach ($configs as $config) {
                if ($config->isEncrypted() && ! $this->sessionOf($config) instanceof ContainerSession) {
                    $this->logCall($call, $configs, 'locked', $token);

                    throw $this->lockedError($config);
                }
            }
            foreach ($configs as $config) {
                $this->touch($config);
            }
            $held = $this->held($base);
            // A project a viewer holds is read through a read-only view with a token's rights (decision 11): the
            // project's own notes and info are never written with a token. The view is not closed: the key is the
            // viewer's.
            $session = $held instanceof HeldContainer
                ? new ContainerSession($base, new ReadOnlyVault($held->session->vault(), "The project's own notes and info are never written with an access token: ask the user to open the project in its viewer and give you its code."), null)
                : ($this->sessionOf($base) ?? resolve(OpenContainer::class)->execute($base));
            try {
                $result = $work($session);
                $this->logCall($call, $configs, 'ok', $token);

                return $result;
            } catch (Throwable $error) {
                $this->logCall($call, $configs, $error instanceof ServiceError ? $error->errorCode : ServiceError::INTERNAL, $token);

                throw $error;
            }
        } finally {
            foreach ($opened as $session) {
                $session->close();
            }
            $this->callSessions = [];
        }
    }

    /**
     * Whether a key is the container's master key: its keypair's secret half is encrypted with it (authenticated), so
     * a wrong key fails before it can write anything.
     */
    private function keyOpens(ContainerConfig $config, string $key): bool
    {
        if ($config->keypair === null) {
            return false;
        }
        $secret = resolve(Keypairs::class)->secretKey($config->keypair, $key);
        if ($secret === null) {
            return false;
        }
        $this->crypto->wipe($secret);

        return true;
    }

    /**
     * @return list<ContainerConfig>
     */
    private function linkedSpacesOf(ContainerConfig $project): array
    {
        return array_values(array_filter($this->store()->spaces(), fn (ContainerConfig $space): bool => $space->linkFor($project->id) !== null));
    }

    /**
     * Drop requests older than 15 minutes and tokens past their end.
     */
    public function forgetExpired(): void
    {
        $now = ($this->now)();
        $this->requests = array_filter($this->requests, fn (AccessRequest $request): bool => $now - $request->createdAt < AccessRequest::LIFETIME);
        $this->tokens = array_filter($this->tokens, fn (AccessToken $token): bool => $now < $token->expiresAt);
    }

    /**
     * An MCP connection went away: its requests and tokens go with it.
     */
    public function forgetAccessOf(int $connection): void
    {
        $this->requests = array_filter($this->requests, fn (AccessRequest $request): bool => $request->connection !== $connection);
        $this->tokens = array_filter($this->tokens, fn (AccessToken $token): bool => $token->connection !== $connection);
    }

    public function shutdown(Service $service): void
    {
        $this->requests = [];
        $this->tokens = [];
        $this->wipeAll($service, 'stopping');
        $this->codes->clear();
        $this->runKey?->wipe();
    }
}
