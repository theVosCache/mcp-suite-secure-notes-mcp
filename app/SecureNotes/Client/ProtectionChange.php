<?php

declare(strict_types=1);

namespace App\SecureNotes\Client;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockService;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\Protection;
use RuntimeException;
use SensitiveParameter;

/**
 * The client half of changing how an open project is protected: it checks the current password and makes a new own
 * password's records here, so no password leaves this process. The service moves the items to a new key.
 */
final readonly class ProtectionChange
{
    public function __construct(private Caller $service) {}

    /**
     * Checks what opens the container now, without keeping anything. The service cannot ask for it: to it, an open
     * container is open.
     */
    public function checkCurrent(ContainerConfig $config, UnlockCredentials $credentials): void
    {
        if ($config->protection === Protection::Keyring) {
            $this->checkKeyring($credentials);
        } elseif ($config->protection === Protection::Own) {
            $key = resolve(UnlockService::class)->unlock($config->ownEncryption(), $credentials);
            resolve(CryptoService::class)->wipe($key);
        }
    }

    /**
     * Unlocks a copy of the keyring and wipes it, and tells the service that its public key was checked: only then it
     * seals a new key to it.
     */
    public function checkKeyring(UnlockCredentials $credentials): void
    {
        $current = $this->service->call('keyring.get')['keyring'];
        throw_unless(is_array($current), RuntimeException::class, 'There is no keyring yet. Create it in the dashboard\'s Security tab.');
        $store = KeyringStore::inMemory(resolve(ContainerPaths::class), KeyringConfig::fromArray($current));
        (new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), resolve(CryptoService::class)))->verify($credentials);
        KeyringCheck::report($this->service, $store->get());
    }

    /**
     * To the keyring, or to no password at all.
     */
    public function to(ContainerConfig $config, Protection $protection): void
    {
        $this->service->call('container.protection', ['kind' => $config->kind->value, 'slug' => $config->slug, 'protection' => $protection->value]);
    }

    /**
     * To its own password: the new master key goes to the service sealed to its run key.
     *
     * @return string the recovery key, to show once
     */
    public function toOwnPassword(ContainerConfig $config, string $runKey, #[SensitiveParameter] string $password): string
    {
        $enrolled = resolve(Credentials::class)->enroll($password);
        $masterKey = $enrolled['master_key'];
        try {
            $sealed = resolve(SealedHandover::class)->seal($masterKey, $config, $runKey);
        } finally {
            resolve(CryptoService::class)->wipe($masterKey);
        }
        $this->service->call('container.protection', [
            'kind' => $config->kind->value,
            'slug' => $config->slug,
            'protection' => Protection::Own->value,
            'encryption' => $enrolled['encryption']->toArray(),
            'sealed_key' => $sealed,
        ]);

        return $enrolled['recovery_key'];
    }
}
