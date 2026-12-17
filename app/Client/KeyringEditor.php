<?php

declare(strict_types=1);

namespace App\Client;

use App\Actions\Keyring\ChangeKeyringPassword;
use App\Actions\Keyring\CreateKeyring;
use App\Containers\ContainerPaths;
use App\Containers\Keypairs;
use App\Crypto\CryptoService;
use App\Data\KeyringConfig;
use App\Keyring\Keyring;
use App\Keyring\KeyringStore;
use App\Unlock\Credentials;
use App\Unlock\UnlockCredentials;
use App\Unlock\UnlockService;
use Closure;
use RuntimeException;

/**
 * Changes the keyring from a client (the CLI, the dashboard): the keyring actions run here on a copy held in memory,
 * with the password, recovery key and security key never leaving this process; the service gets the new keyring
 * (wrapped keys only) with the hash of the one it replaces.
 */
final readonly class KeyringEditor
{
    public function __construct(private Caller $service) {}

    /**
     * @return string the recovery key, to show the user once
     */
    public function create(string $password): string
    {
        $current = $this->service->call('keyring.get');
        throw_if($current['keyring'] !== null, RuntimeException::class, 'There already is a keyring.');
        $store = KeyringStore::inMemory(resolve(ContainerPaths::class), null);
        $recovery = (new CreateKeyring($store, resolve(Credentials::class), resolve(Keypairs::class), resolve(CryptoService::class)))->execute($password);
        $this->send($store, null);
        // Made here a moment ago: its public key is the one that belongs to it.
        KeyringCheck::report($this->service, $store->get());

        return $recovery;
    }

    public function changePassword(UnlockCredentials $current, string $newPassword): void
    {
        $this->edit(function (Keyring $keyring) use ($current, $newPassword): void {
            (new ChangeKeyringPassword($keyring, resolve(Credentials::class)))->execute($current, $newPassword);
        });
    }

    /**
     * Work on the keyring here, on an in-memory copy (a password or key change), and send the result.
     *
     * @param  Closure(Keyring, KeyringStore): void  $work
     */
    public function edit(Closure $work): void
    {
        $current = $this->service->call('keyring.get');
        throw_unless(is_array($current['keyring']), RuntimeException::class, 'There is no keyring yet. Create one with `securenotes keyring:create`.');
        $store = KeyringStore::inMemory(resolve(ContainerPaths::class), KeyringConfig::fromArray($current['keyring']));
        $work(new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), resolve(CryptoService::class)), $store);
        $this->send($store, is_string($current['hash']) ? $current['hash'] : null);
        // Every change needed the current credentials (an unlock that checks the public key).
        KeyringCheck::report($this->service, $store->get());
    }

    private function send(KeyringStore $store, ?string $hash): void
    {
        $this->service->call('keyring.replace', ['keyring' => $store->get()->toArray(), 'hash' => $hash]);
    }
}
