<?php

declare(strict_types=1);

namespace Tests\Support;

use App\SecureNotes\Crypto\Unlock\Fido2\Fido2Runner;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;

/**
 * Behaves like a security key: the same credential and salt always give the same secret, other
 * inputs give unrelated ones. No hardware needed.
 */
final class FakeFido2Runner implements Fido2Runner
{
    public bool $toolsInstalled = true;

    public bool $present = true;

    public bool $timeOutNextTouch = false;

    /**
     * @var array<string, string> credential id => the secret the "key" holds for it
     */
    public array $credentials = [];

    /**
     * @var list<array{call: string, uv: bool}>
     */
    public array $calls = [];

    /**
     * @var list<?string> the PIN given to each assertion (null when none was given)
     */
    public array $pins = [];

    public bool $supportsPin = true;

    /**
     * The PIN the "key" accepts when it is asked for one; a different one gives a wrong-PIN error.
     */
    public string $correctPin = '1234';

    public function isAvailable(): bool
    {
        return $this->unavailableReason() === null;
    }

    public function unavailableReason(): ?string
    {
        return match (true) {
            ! $this->toolsInstalled => HardwareKeyUnavailable::toolsMissing('fido2-token')->getMessage(),
            ! $this->present => HardwareKeyUnavailable::noDevice()->getMessage(),
            default => null,
        };
    }

    public function makeCredential(string $relyingParty, bool $userVerification): string
    {
        $this->ready();
        $this->calls[] = ['call' => 'make', 'uv' => $userVerification];

        $id = base64_encode(random_bytes(32));
        $this->credentials[$id] = random_bytes(32);

        return $id;
    }

    public function supportsPinEntry(): bool
    {
        return $this->supportsPin;
    }

    public function hmacSecret(string $credentialId, string $salt, string $relyingParty, bool $userVerification, ?string $pin = null): string
    {
        $this->ready();
        $this->pins[] = $pin;

        if ($userVerification && $pin !== null && $pin !== $this->correctPin) {
            throw HardwareKeyUnavailable::wrongPin();
        }

        $this->calls[] = ['call' => 'assert', 'uv' => $userVerification];

        if (! isset($this->credentials[$credentialId])) {
            throw HardwareKeyUnavailable::wrongKey();
        }

        return hash_hmac('sha256', $salt.$relyingParty, $this->credentials[$credentialId], true);
    }

    /**
     * Plug in a different physical key that knows none of the credentials.
     */
    public function swapKey(): void
    {
        $this->credentials = [];
    }

    public function touches(): int
    {
        return count($this->calls);
    }

    private function ready(): void
    {
        if (! $this->toolsInstalled) {
            throw HardwareKeyUnavailable::toolsMissing('fido2-token');
        }

        if (! $this->present) {
            throw HardwareKeyUnavailable::noDevice();
        }

        if ($this->timeOutNextTouch) {
            $this->timeOutNextTouch = false;

            throw HardwareKeyUnavailable::timedOut();
        }
    }
}
