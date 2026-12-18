<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

use Closure;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * The viewer codes of this service run and the AI sessions bound to them (the viewer code rework). A code is made when
 * a viewer's container is open and unlocked, and ends on a lock, when the viewer goes, on a renew and when the service
 * stops; its bindings end with it. Only a keyed hash of each code is kept (a key per service run); the code itself is
 * answered once to its own viewer. Wrong codes are limited per connection and across the service.
 */
final class ViewerCodes
{
    public const int WRONG_PER_CONNECTION = 5;

    public const int WRONG_PER_SERVICE = 30;

    public const int LIMIT_SECONDS = 60;

    public const array REASONS = ['locked', 'exited', 'renewed', 'dropped', 'stopped'];

    private string $key;

    /** @var array<int, ViewerCode> the live code of each viewer connection */
    private array $codes = [];

    /** @var array<int, CodeBinding> the binding of each MCP connection */
    private array $bindings = [];

    /** @var array<int, string> MCP connection => why its binding ended, until its next call is told */
    private array $ended = [];

    /** @var array<int, int> MCP connection => wrong codes in a row */
    private array $wrong = [];

    /** @var array<int, int> MCP connection => limited until */
    private array $limitedUntil = [];

    /** @var list<int> when wrong codes were given, across the service, in the last minute */
    private array $wrongTimes = [];

    private int $serviceLimitedUntil = 0;

    /** @var array<string, true> the hashes of every code issued in this run: a code is never issued twice */
    private array $issued = [];

    /** @var Closure(): string */
    private readonly Closure $generate;

    /**
     * @param  Closure(): int  $now
     * @param  (Closure(): string)|null  $generate  makes a code in the XXX-YYY shape (tests give their own)
     */
    public function __construct(private readonly Closure $now, ?Closure $generate = null)
    {
        $this->key = random_bytes(32);
        $this->generate = $generate ?? AccessCode::generate(...);
    }

    /**
     * A new code for a viewer, replacing its old one (whose bindings end with $reason). Returns the code, once.
     */
    public function issue(int $viewer, string $target, Service $service, string $reason = 'renewed'): string
    {
        $this->end($viewer, $reason, $service);
        // A code is never issued twice in a run: not to two viewers at once, and an ended code never comes back.
        do {
            $code = ($this->generate)();
            $hash = $this->hash($code);
        } while (isset($this->issued[$hash]));
        $this->issued[$hash] = true;
        $this->codes[$viewer] = new ViewerCode($this->newId('vc'), $viewer, $target, $hash, ($this->now)());

        return $code;
    }

    public function has(int $viewer): bool
    {
        return isset($this->codes[$viewer]);
    }

    /**
     * The id of a viewer's live code (never the code): events name it, so a viewer knows which code ended.
     */
    public function idOf(int $viewer): ?string
    {
        return $this->codes[$viewer]->id ?? null;
    }

    /**
     * End a viewer's code and every binding to it.
     */
    public function end(int $viewer, string $reason, Service $service): void
    {
        $code = $this->codes[$viewer] ?? null;
        if ($code === null) {
            return;
        }
        unset($this->codes[$viewer]);
        foreach ($this->bindings as $connection => $binding) {
            if ($binding->codeId === $code->id) {
                $this->unbind($connection, $reason, $service);
            }
        }
        // The viewer is told apart from any key or session: a plain container has neither (never the code itself).
        $service->emit('code.ended', [...$this->where($code->target), 'code_id' => $code->id, 'reason' => $reason]);
    }

    /**
     * End every code (`securenotes lock`, the service stops).
     */
    public function endAll(string $reason, Service $service): void
    {
        foreach (array_keys($this->codes) as $viewer) {
            $this->end($viewer, $reason, $service);
        }
    }

    /**
     * End the codes of every viewer whose container this is ("kind:slug"): it was locked.
     */
    public function endFor(string $target, string $reason, Service $service): void
    {
        foreach ($this->codes as $viewer => $code) {
            if ($code->target === $target) {
                $this->end($viewer, $reason, $service);
            }
        }
    }

    /**
     * Bind an MCP connection to the viewer whose code this is. Wrong codes count towards the limits.
     */
    public function bind(int $connection, string $client, string $given, Service $service): CodeBinding
    {
        $now = ($this->now)();
        $this->checkLimits($connection, $now);
        $code = $this->find($given);
        if (! $code instanceof ViewerCode) {
            $this->recordWrong($connection, $now, $service);

            throw new ServiceError('code_invalid', 'There is no open viewer with that code: ask the user for the code at the top right of the project or space viewer.');
        }
        unset($this->wrong[$connection], $this->ended[$connection]);
        $this->unbind($connection, null, $service);
        $binding = new CodeBinding($this->newId('ai'), $connection, $client, $code->id, $code->viewer, $code->target, $now, $now);
        $this->bindings[$connection] = $binding;
        $service->emit('ai.bound', [...$this->where($code->target), 'binding' => $binding->id, 'client' => $client]);

        return $binding;
    }

    /**
     * The target ("kind:slug") of the viewer whose code this is, without binding: for a session that already holds a
     * token for it (the token comes first). A wrong code counts towards the limits.
     */
    public function targetOf(int $connection, string $given, Service $service): string
    {
        $now = ($this->now)();
        $this->checkLimits($connection, $now);
        $code = $this->find($given);
        if (! $code instanceof ViewerCode) {
            $this->recordWrong($connection, $now, $service);

            throw new ServiceError('code_invalid', 'There is no open viewer with that code: ask the user for the code at the top right of the project or space viewer.');
        }

        return $code->target;
    }

    public function bindingOf(int $connection): ?CodeBinding
    {
        return $this->bindings[$connection] ?? null;
    }

    /**
     * Why the connection's binding ended, once: the next call after it is told, then it is forgotten.
     */
    public function takeEnded(int $connection): ?string
    {
        $reason = $this->ended[$connection] ?? null;
        unset($this->ended[$connection]);

        return $reason;
    }

    /**
     * End one binding: dropped by its viewer ($reason), switched to another pick or gone (null: nobody to tell).
     */
    public function unbind(int $connection, ?string $reason, Service $service): void
    {
        $binding = $this->bindings[$connection] ?? null;
        if ($binding === null) {
            return;
        }
        unset($this->bindings[$connection]);
        if ($reason !== null) {
            $this->ended[$connection] = $reason;
        }
        $service->emit('ai.unbound', [...$this->where($binding->target), 'binding' => $binding->id, 'client' => $binding->client, 'reason' => $reason ?? 'closed']);
    }

    /**
     * An MCP connection went away: its binding and what was kept for it go.
     */
    public function forget(int $connection, Service $service): void
    {
        $this->unbind($connection, null, $service);
        unset($this->ended[$connection], $this->wrong[$connection], $this->limitedUntil[$connection]);
    }

    /**
     * @return list<CodeBinding> the sessions bound to a viewer's code
     */
    public function bindingsOf(int $viewer): array
    {
        $code = $this->codes[$viewer] ?? null;

        return $code === null ? [] : array_values(array_filter($this->bindings, fn (CodeBinding $binding): bool => $binding->codeId === $code->id));
    }

    /**
     * Drop one session bound to this viewer's code.
     */
    public function drop(int $viewer, string $id, Service $service): void
    {
        foreach ($this->bindingsOf($viewer) as $binding) {
            if ($binding->id === $id) {
                $this->unbind($binding->connection, 'dropped', $service);

                return;
            }
        }

        throw ServiceError::notFound('No AI session with that id uses this viewer\'s code.');
    }

    /**
     * @return list<array{kind: string, slug: string, sessions: int}> the live codes, without the codes
     */
    public function summary(): array
    {
        return array_values(array_map(fn (ViewerCode $code): array => [
            ...$this->where($code->target),
            'sessions' => count($this->bindingsOf($code->viewer)),
        ], $this->codes));
    }

    /**
     * Every code and binding goes, and the hash key is overwritten (the service stops).
     */
    public function clear(): void
    {
        $this->codes = [];
        $this->bindings = [];
        $this->ended = [];
        $this->issued = [];
        $old = $this->key;
        $this->key = random_bytes(32);
        sodium_memzero($old);
    }

    /**
     * A code as typed: upper case, without the dash or spaces. Null when it cannot be a code.
     */
    public static function normalize(string $given): ?string
    {
        $plain = strtoupper(str_replace(['-', ' '], '', trim($given)));

        return preg_match('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{6}$/', $plain) === 1 ? $plain : null;
    }

    private function find(string $given): ?ViewerCode
    {
        $plain = self::normalize($given);
        if ($plain === null) {
            return null;
        }
        $hash = $this->hash($plain);
        $found = null;
        foreach ($this->codes as $code) {
            if (hash_equals($code->hash, $hash)) {
                $found = $code;
            }
        }

        return $found;
    }

    /**
     * An id that is unique across service runs too (a counter would start again after a restart, and a viewer that
     * remembered an old id could then name a new session or code).
     */
    private function newId(string $prefix): string
    {
        return $prefix.'-'.bin2hex(random_bytes(8));
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', str_replace('-', '', $code), $this->key);
    }

    private function checkLimits(int $connection, int $now): void
    {
        $until = max($this->limitedUntil[$connection] ?? 0, $this->serviceLimitedUntil);
        throw_if($now < $until, ServiceError::class, 'code_limited', 'Too many wrong codes: wait a minute, then ask the user for the code again.', ['retry_after_seconds' => $until - $now]);
    }

    private function recordWrong(int $connection, int $now, Service $service): void
    {
        $this->wrong[$connection] = ($this->wrong[$connection] ?? 0) + 1;
        if ($this->wrong[$connection] >= self::WRONG_PER_CONNECTION) {
            $this->limitedUntil[$connection] = $now + self::LIMIT_SECONDS;
            $this->wrong[$connection] = 0;
        }
        $this->wrongTimes = [...array_values(array_filter($this->wrongTimes, fn (int $time): bool => $now - $time < self::LIMIT_SECONDS)), $now];
        if (count($this->wrongTimes) >= self::WRONG_PER_SERVICE) {
            $this->serviceLimitedUntil = $now + self::LIMIT_SECONDS;
            $this->wrongTimes = [];
            $service->emit('code.limited', ['scope' => 'service', 'retry_after_seconds' => self::LIMIT_SECONDS]);
        }
    }

    /**
     * @return array{kind: string, slug: string}
     */
    private function where(string $target): array
    {
        [$kind, $slug] = explode(':', $target, 2);

        return ['kind' => $kind, 'slug' => $slug];
    }
}
