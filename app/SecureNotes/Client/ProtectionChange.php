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
     *
     * @return int how many access tokens ended with it
     */
    public function to(ContainerConfig $config, Protection $protection): int
    {
        return $this->send(['kind' => $config->kind->value, 'slug' => $config->slug, 'protection' => $protection->value]);
    }

    /**
     * Prepares the change to its own password, so that the user can write the recovery key down before anything changes:
     * the new master key goes to the service sealed to its run key.
     *
     * @return array{recovery_key: string, change: array<string, mixed>} the change is for send()
     */
    public function toOwnPassword(ContainerConfig $config, string $runKey, #[SensitiveParameter] string $password): array
    {
        $enrolled = resolve(Credentials::class)->enroll($password);
        $masterKey = $enrolled['master_key'];
        try {
            $sealed = resolve(SealedHandover::class)->seal($masterKey, $config, $runKey);
        } finally {
            resolve(CryptoService::class)->wipe($masterKey);
        }

        return ['recovery_key' => $enrolled['recovery_key'], 'change' => [
            'kind' => $config->kind->value,
            'slug' => $config->slug,
            'protection' => Protection::Own->value,
            'encryption' => $enrolled['encryption']->toArray(),
            'sealed_key' => $sealed,
        ]];
    }

    /**
     * Whether a container has the protection a change asked for. The kind alone does not tell for an own password: it
     * may be another password's, so its records must be the ones that were sent.
     *
     * @param  array<string, mixed>  $config  the container's config now
     * @param  array<string, mixed>|null  $encryption  the records that were sent, for an own password
     */
    public static function isMade(array $config, Protection $target, ?array $encryption): bool
    {
        return ($config['protection'] ?? null) === $target->value
            && ($target !== Protection::Own || ($encryption !== null && ($config['encryption'] ?? null) === $encryption));
    }

    /**
     * @param  array<string, mixed>  $change
     * @return int how many access tokens ended with it
     */
    public function send(array $change): int
    {
        return (int) ($this->service->call('container.protection', $change)['tokens_ended'] ?? 0);
    }
}
