<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Unlock;

use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;

/**
 * What the unlock methods and actions share about hardware keys.
 */
final readonly class HardwareKeys
{
    /**
     * The "site" a credential is created for. It only has to stay the same.
     */
    public const string RELYING_PARTY = 'securenotes.local';

    public function __construct(private Fido2Runner $runner, private PinHandover $handover) {}

    public function runner(): Fido2Runner
    {
        return $this->runner;
    }

    /**
     * Create a credential on the key and read its secret once. Needs the PIN once and two touches.
     * The caller wraps something with the secret and must wipe it afterwards.
     *
     * @return array{credential_id: string, rp_id: string, salt: string, uv: bool, secret: string}
     */
    public function enroll(bool $userVerification): array
    {
        $credentialId = $this->runner->makeCredential(self::RELYING_PARTY, $userVerification);
        $salt = random_bytes(32);

        return [
            'credential_id' => $credentialId,
            'rp_id' => self::RELYING_PARTY,
            'salt' => base64_encode($salt),
            'uv' => $userVerification,
            'secret' => $this->runner->hmacSecret($credentialId, $salt, self::RELYING_PARTY, $userVerification),
        ];
    }

    /**
     * Read the secret of an enrolled key again. Needs a touch (and the PIN if the key was
     * enrolled with user verification).
     *
     * @param  array<string, mixed>  $record
     */
    public function secretFor(array $record): string
    {
        return $this->runner->hmacSecret(
            (string) $record['credential_id'],
            (string) base64_decode((string) $record['salt'], true),
            (string) ($record['rp_id'] ?? self::RELYING_PARTY),
            (bool) ($record['uv'] ?? false),
            $this->handover->pin(),
        );
    }
}
