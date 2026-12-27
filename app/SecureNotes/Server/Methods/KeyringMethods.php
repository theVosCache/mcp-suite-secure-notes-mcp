<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Methods;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Server\ServiceState;
use TheVosCache\McpSuite\Service\Server\Call;
use TheVosCache\McpSuite\Service\Server\Handler;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * keyring.get and keyring.replace. keyring.json holds only wrapped keys and a public key, so a client may read it:
 * it unlocks the keyring in its own process. A client sends back what changed (a new keyring, a new password or
 * security key record); the service checks it was based on the keyring as it is now and stores it. No password and
 * no unwrapped key ever comes here.
 */
final readonly class KeyringMethods implements Handler
{
    public function __construct(private ServiceState $state) {}

    public function methods(): array
    {
        return ['keyring.get', 'keyring.replace', 'keyring.verified'];
    }

    public function handle(Call $call): array
    {
        return match ($call->method) {
            'keyring.get' => $this->get(),
            'keyring.replace' => $this->replace($call),
            'keyring.verified' => $this->verified($call),
            default => throw ServiceError::notFound("No method {$call->method}."),
        };
    }

    /**
     * The keyring as plain data and the hash a change must name; both null when there is none.
     *
     * @return array{keyring: array<string, mixed>|null, hash: string|null}
     */
    public static function current(): array
    {
        $path = resolve(ContainerPaths::class)->keyring();
        if (! is_file($path)) {
            return ['keyring' => null, 'hash' => null];
        }
        $contents = (string) file_get_contents($path);
        $data = json_decode($contents, true);

        return ['keyring' => is_array($data) ? $data : null, 'hash' => hash('sha256', $contents)];
    }

    /**
     * A client unlocked the keyring in its own process and found that its public key belongs to its secret half: the
     * service seals new keyring containers to that key this run, as long as keyring.json still holds it.
     *
     * @return array<string, mixed>
     */
    private function verified(Call $call): array
    {
        $given = base64_decode($call->string('public_key'), true);
        $current = self::current()['keyring'];
        $public = is_array($current) ? KeyringConfig::fromArray($current)->keypair->publicKey() : null;
        if ($given === false || $public === null || ! hash_equals($public, $given)) {
            throw ServiceError::refused('That is not the public key keyring.json holds now.');
        }
        $this->state->verifiedKeyringKey = $public;

        return ['verified' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function get(): array
    {
        return self::current();
    }

    /**
     * @return array<string, mixed>
     */
    private function replace(Call $call): array
    {
        $data = $call->params['keyring'] ?? null;
        if (! is_array($data)) {
            throw ServiceError::invalid('keyring.replace needs the keyring.');
        }
        try {
            $new = KeyringConfig::fromArray($data);
        } catch (Throwable) {
            throw ServiceError::invalid('That is not a keyring.');
        }

        $current = self::current();
        if (is_array($current['keyring']) && $current['keyring'] === $new->toArray()) {
            // Sent again after its answer got lost: it is stored already.
            return ['keyring' => ['id' => $new->id, 'policy' => self::policy($new)], 'hash' => $current['hash']];
        }
        $hash = $call->params['hash'] ?? null;
        if ($hash !== $current['hash']) {
            throw new ServiceError('conflict', $current['hash'] === null
                ? 'There is no keyring yet: create one instead.'
                : 'The keyring changed since it was read: read it again and redo the change.');
        }
        if (is_array($current['keyring']) && ($current['keyring']['id'] ?? null) !== $new->id) {
            throw ServiceError::refused('A keyring cannot be swapped for another one: the projects and spaces on it are sealed to its id.');
        }
        if (! $new->encryption->has(UnlockMethodType::Recovery)) {
            throw ServiceError::invalid('A keyring always keeps its recovery key.');
        }

        resolve(KeyringStore::class)->save($new);
        $what = $current['hash'] === null ? 'created' : 'replaced';
        $call->service->emit('keyring.changed', ['what' => $what]);
        $this->state->log->write("keyring {$what} by {$call->connection->kind}.");

        return ['keyring' => ['id' => $new->id, 'policy' => self::policy($new)], 'hash' => self::current()['hash']];
    }

    public static function policy(KeyringConfig $keyring): string
    {
        return $keyring->encryption->policy()->value;
    }
}
