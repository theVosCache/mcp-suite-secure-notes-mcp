<?php

declare(strict_types=1);

namespace App\SecureNotes\Containers;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\Keypair;

/**
 * Keypairs for the keyring and for encrypted containers: the secret half is encrypted with the owner's master key.
 */
final readonly class Keypairs
{
    public function __construct(private CryptoService $crypto) {}

    public function generate(string $masterKey): Keypair
    {
        $keypair = $this->crypto->generateKeypair();
        $stored = new Keypair(base64_encode($keypair['public']), $this->crypto->encryptKeypairSecret($keypair['secret'], $masterKey));
        $this->crypto->wipe($keypair['secret']);

        return $stored;
    }

    /**
     * The secret half, with the owner's master key. Null when the key is wrong or the record damaged.
     */
    public function secretKey(Keypair $keypair, string $masterKey): ?string
    {
        return $this->crypto->decryptKeypairSecret($keypair->sealedSecret, $masterKey);
    }

    /**
     * The same keypair with its secret half moved to another master key (a protection change).
     */
    public function rekey(Keypair $keypair, string $oldMasterKey, string $newMasterKey): ?Keypair
    {
        $secret = $this->secretKey($keypair, $oldMasterKey);
        if ($secret === null) {
            return null;
        }

        $moved = new Keypair($keypair->public, $this->crypto->encryptKeypairSecret($secret, $newMasterKey));
        $this->crypto->wipe($secret);

        return $moved;
    }
}
