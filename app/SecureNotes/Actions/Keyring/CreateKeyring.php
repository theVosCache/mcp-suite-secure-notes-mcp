<?php

declare(strict_types=1);

namespace App\SecureNotes\Actions\Keyring;

use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Crypto\Unlock\Credentials;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use Illuminate\Support\Str;

final readonly class CreateKeyring
{
    public function __construct(
        private KeyringStore $store,
        private Credentials $credentials,
        private Keypairs $keypairs,
        private CryptoService $crypto,
    ) {}

    /**
     * @return string the recovery key, shown to the user once
     *
     * @throws KeyringUnavailable when there already is one
     */
    public function execute(string $password): string
    {
        if ($this->store->exists()) {
            throw KeyringUnavailable::exists();
        }

        $enrolled = $this->credentials->enroll($password);
        $masterKey = $enrolled['master_key'];

        $this->store->save(new KeyringConfig(
            id: (string) Str::uuid(),
            createdAt: now()->toIso8601String(),
            encryption: $enrolled['encryption'],
            keypair: $this->keypairs->generate($masterKey),
        ));
        $this->crypto->wipe($masterKey);

        return $enrolled['recovery_key'];
    }
}
