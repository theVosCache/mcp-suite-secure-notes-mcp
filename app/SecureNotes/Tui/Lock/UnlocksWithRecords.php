<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Lock;

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Unlock\HardwareKeys;
use App\SecureNotes\Crypto\Unlock\PinHandover;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Enums\UnlockPolicy;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use Closure;
use SensitiveParameter;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Lock\UnlockFailed;
use TheVosCache\McpSuite\Tui\Lock\UnlockPolicy as ScreenPolicy;

/**
 * What a lock screen needs from the unlock records it opens with: the policy, whether a security key (one that wants
 * its PIN) takes part in an attempt, and how the PIN reaches the key.
 */
trait UnlocksWithRecords
{
    /**
     * The unlock records, or null when there are none (or they cannot be read).
     */
    abstract private function records(): ?EncryptionConfig;

    public function policy(): ScreenPolicy
    {
        return match ($this->records()?->policy()) {
            UnlockPolicy::PasswordOrKey => ScreenPolicy::PasswordOrKey,
            UnlockPolicy::PasswordAndKey => ScreenPolicy::PasswordAndKey,
            default => ScreenPolicy::PasswordOnly,
        };
    }

    public function asksForPin(#[SensitiveParameter] ?string $typed, bool $hardware): bool
    {
        return $this->usesKey($typed, $hardware) && $this->hasPinKey() && resolve(HardwareKeys::class)->runner()->supportsPinEntry();
    }

    private function usesKey(#[SensitiveParameter] ?string $typed, bool $hardware): bool
    {
        return $hardware
            || ($typed !== null && $this->policy() === ScreenPolicy::PasswordAndKey && resolve(CryptoService::class)->parseRecoveryKey($typed) === null);
    }

    private function hasPinKey(): bool
    {
        foreach ($this->records()?->keys() ?? [] as $key) {
            if ($key['uv'] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs the work that unlocks: with the PIN from the lock screen at hand, or on the normal terminal when the key's
     * own tool has to ask for it. A touch alone needs no terminal. What went wrong is said in the user's words.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  Closure(Closure, ?string): mixed  $suspend
     * @return T
     *
     * @throws UnlockFailed
     */
    private function withKey(Closure $work, bool $usesKey, Closure $suspend, #[SensitiveParameter] ?string $pin): mixed
    {
        try {
            if ($pin !== null) {
                return resolve(PinHandover::class)->with($pin, $work);
            }

            return $usesKey && $this->hasPinKey()
                ? $suspend($work, 'Touch your security key when it blinks. Enter its PIN if asked.')
                : $work();
        } catch (InvalidCredentials|HardwareKeyUnavailable|KeyringUnavailable|ServiceError $problem) {
            throw new UnlockFailed($problem->getMessage());
        }
    }
}
