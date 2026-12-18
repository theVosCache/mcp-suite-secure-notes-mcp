<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock\Fido2;

use App\SecureNotes\Exceptions\HardwareKeyUnavailable;

/**
 * Talks to a FIDO2 security key. Behind an interface so tests do not need hardware.
 * Both calls may ask for a touch, and for the key's PIN on the terminal.
 */
interface Fido2Runner
{
    /**
     * Whether the tools are installed and a key is plugged in.
     */
    public function isAvailable(): bool;

    /**
     * Why isAvailable() is false, for the user.
     */
    public function unavailableReason(): ?string;

    /**
     * Create a credential on the key (nothing is stored on the key itself) with the hmac-secret
     * extension.
     *
     * @return string the credential id, base64
     *
     * @throws HardwareKeyUnavailable
     */
    public function makeCredential(string $relyingParty, bool $userVerification): string;

    /**
     * Ask the key for the secret that belongs to this credential and salt. The same inputs always
     * give the same 32 bytes; other inputs give unrelated bytes.
     *
     * With user verification the key wants its PIN. Given $pin, it is handed to the tool directly and nothing is
     * shown on the terminal, so the caller can stay in its own screen; without it the tool asks on the terminal.
     *
     * @return string 32 raw bytes
     *
     * @throws HardwareKeyUnavailable
     */
    public function hmacSecret(string $credentialId, string $salt, string $relyingParty, bool $userVerification, ?string $pin = null): string;

    /**
     * Whether a PIN can be handed to hmacSecret() instead of being asked on the terminal.
     */
    public function supportsPinEntry(): bool;
}
