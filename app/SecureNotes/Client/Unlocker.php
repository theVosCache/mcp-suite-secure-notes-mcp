<?php

declare(strict_types=1);

namespace App\SecureNotes\Client;

use App\SecureNotes\Containers\ContainerKeys;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Crypto\Keyring\UnlockedKeyring;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockService;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\Protection;
use RuntimeException;

/**
 * The client half of unlocking (decision 4), for a container TUI: it opens the container in the service (tui.open),
 * unlocks the keyring or the container's own records here with what the user typed or the security key, seals each
 * master key to the service's run key, wipes everything, and sends only the seals. Nothing it unlocked stays in
 * this process.
 */
final class Unlocker
{
    /** @var array<string, mixed>|null the tui.open answer */
    private ?array $opened = null;

    /** The viewer's code while its container is open and unlocked (the viewer code rework); null while locked. */
    public ?string $code = null;

    /** The id of that code, as the service's events name it. */
    public ?string $codeId = null;

    public function __construct(private readonly Caller $service) {}

    /**
     * @return array<string, mixed> the tui.open answer: run key, container, linked spaces
     */
    public function open(string $kind, string $slug): array
    {
        $this->opened = $this->service->call('tui.open', ['kind' => $kind, 'slug' => $slug]);
        $this->keepCode($this->opened);

        return $this->opened;
    }

    /**
     * Unlock the opened container: a keyring one together with its locked keyring spaces, an own one with its own
     * credentials. A plain container needs nothing.
     *
     * @return list<string> the slugs the service unlocked
     */
    public function unlock(UnlockCredentials $credentials): array
    {
        $opened = $this->opened();
        $config = ContainerConfig::fromArray($opened['container']['config']);
        $targets = [$config];
        if ($config->protection === Protection::Keyring) {
            foreach ($opened['spaces'] as $space) {
                $spaceConfig = ContainerConfig::fromArray($space['config']);
                if ($space['locked'] && $spaceConfig->protection === Protection::Keyring) {
                    $targets[] = $spaceConfig;
                }
            }
        }

        return $this->seal($targets, $credentials);
    }

    /**
     * Unlock one locked space linked to the opened project with its own password (or the keyring's).
     *
     * @return list<string>
     */
    public function unlockSpace(string $slug, UnlockCredentials $credentials): array
    {
        $this->refresh();
        foreach ($this->opened()['spaces'] as $space) {
            if ($space['slug'] === $slug) {
                return $this->seal([ContainerConfig::fromArray($space['config'])], $credentials);
            }
        }

        throw new RuntimeException("'{$slug}' is not linked to this project.");
    }

    /**
     * Ask the service again for the opened container and its linked spaces (links may have changed).
     *
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $container = $this->opened()['container'];

        return $this->open((string) $container['kind'], (string) $container['slug']);
    }

    /**
     * @return list<string> what the service wiped
     */
    public function lock(): array
    {
        $this->code = null;
        $this->codeId = null;

        return array_values(array_map(strval(...), (array) $this->service->call('lock')['locked']));
    }

    /**
     * A new code; the AI sessions that used the old one lose their access.
     */
    public function renewCode(): string
    {
        $answer = $this->service->call('tui.code.renew');
        $this->keepCode($answer);

        return (string) $this->code;
    }

    /**
     * A code ended elsewhere (the idle lock, `securenotes lock`): forget it, unless the one that ended is an older code
     * than the one held now. Without an id: forget whatever is held (the connection was lost).
     */
    public function forgetCode(?string $id = null): void
    {
        if ($id !== null && $id !== $this->codeId) {
            return;
        }
        $this->code = null;
        $this->codeId = null;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function keepCode(array $answer): void
    {
        if (isset($answer['code']) && is_string($answer['code'])) {
            $this->code = $answer['code'];
            $this->codeId = isset($answer['code_id']) && is_string($answer['code_id']) ? $answer['code_id'] : null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function opened(): array
    {
        return $this->opened ?? throw new RuntimeException('Open a container first.');
    }

    /**
     * @param  list<ContainerConfig>  $targets
     * @return list<string>
     */
    private function seal(array $targets, UnlockCredentials $credentials): array
    {
        $runKey = base64_decode((string) ($this->opened()['run_key'] ?? ''), true);
        throw_if($runKey === false || $runKey === '', RuntimeException::class, 'The service gave no run key.');
        $keyring = $this->keyringFor($targets, $credentials);
        $handover = resolve(SealedHandover::class);
        $crypto = resolve(CryptoService::class);
        $seals = [];
        try {
            foreach ($targets as $target) {
                if (! $target->isEncrypted()) {
                    continue;
                }
                $masterKey = resolve(ContainerKeys::class)->masterKey($target, $keyring, $target->protection === Protection::Own ? $credentials : null);
                try {
                    $seals[$target->id] = $handover->seal((string) $masterKey, $target, $runKey);
                } finally {
                    $crypto->wipe($masterKey);
                }
            }
        } finally {
            $keyring?->wipe();
        }

        $answer = $this->service->call('unlock', ['seals' => (object) $seals]);
        $this->keepCode($answer);

        return array_values((array) $answer['unlocked']);
    }

    /**
     * @param  list<ContainerConfig>  $targets
     */
    private function keyringFor(array $targets, UnlockCredentials $credentials): ?UnlockedKeyring
    {
        foreach ($targets as $target) {
            if ($target->protection === Protection::Keyring) {
                $current = $this->service->call('keyring.get');
                throw_unless(is_array($current['keyring']), RuntimeException::class, 'There is no keyring yet.');
                $store = KeyringStore::inMemory(resolve(ContainerPaths::class), KeyringConfig::fromArray($current['keyring']));

                $unlocked = (new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), resolve(CryptoService::class)))->unlock($credentials);
                // The public key was checked against the secret in unlock(): the service may seal new keys to it.
                KeyringCheck::report($this->service, $store->get());

                return $unlocked;
            }
        }

        return null;
    }
}
