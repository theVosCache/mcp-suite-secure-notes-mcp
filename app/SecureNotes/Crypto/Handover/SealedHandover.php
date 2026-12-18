<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Handover;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Exceptions\DecryptionFailed;

/**
 * Hands a container's master key from the process that unlocked it (a TUI) to the service: sealed to the service's
 * run key, bound to the container's id and vault generation. Sealed boxes carry no associated data, so the binding
 * is inside the sealed message and checked when it is opened: a seal for another container, an older vault
 * generation, another run key, or a changed seal opens nothing.
 */
final readonly class SealedHandover
{
    private const string CONTEXT = 'securenotes-handover-v1';

    public function __construct(private CryptoService $crypto) {}

    /**
     * The master key sealed to a run key's public half, base64-encoded, for one container as it is now.
     */
    public function seal(string $masterKey, ContainerConfig $config, string $runPublicKey): string
    {
        $message = self::CONTEXT."\0".$config->id."\0".$config->vaultGeneration."\0".$masterKey;

        try {
            return base64_encode($this->crypto->seal($message, $runPublicKey));
        } finally {
            $this->crypto->wipe($message);
        }
    }

    /**
     * The master key in a seal, after checking that it was made for this container and vault generation.
     *
     * @throws DecryptionFailed
     */
    public function open(string $sealed, ContainerConfig $config, RunKey $runKey): string
    {
        $blob = base64_decode($sealed, true);
        $message = $blob === false ? null : $runKey->open($blob);
        if ($message === null) {
            throw DecryptionFailed::make();
        }

        try {
            $parts = explode("\0", $message, 4);
            if (count($parts) !== 4 || $parts[0] !== self::CONTEXT || $parts[1] !== $config->id || $parts[2] !== (string) $config->vaultGeneration) {
                throw DecryptionFailed::make();
            }

            return $parts[3];
        } finally {
            $this->crypto->wipe($message);
        }
    }
}
