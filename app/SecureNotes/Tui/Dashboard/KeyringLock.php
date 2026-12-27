<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Client\KeyringCheck;
use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Containers\Keypairs;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Keyring\Keyring;
use App\SecureNotes\Crypto\Keyring\KeyringStore;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Unlock\UnlockService;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\UnlockMethodType;
use App\SecureNotes\Tui\Lock\UnlocksWithRecords;
use Closure;
use SensitiveParameter;
use TheVosCache\McpSuite\Tui\Lock\Lockable;
use TheVosCache\McpSuite\Tui\Lock\UnlockFailed;
use TheVosCache\McpSuite\Tui\Lock\UnlockPlan;
use TheVosCache\McpSuite\Tui\Lock\UnlockStep;
use Throwable;

/**
 * Locks the dashboard behind the keyring (as mdvrc's): it opens with the keyring password, a recovery key or a
 * security key, checked in this process on a copy of the keyring (unlocked and wiped at once), and holds nothing.
 * Without a keyring there is nothing to lock. It stops someone at the keyboard; the files are protected on their own.
 */
final class KeyringLock implements Lockable
{
    use UnlocksWithRecords;

    /** Locked from the start when there is a keyring. A keyring created from the dashboard leaves it open. */
    private bool $locked;

    /** Whether it had a keyring that could be read: then it can still be locked when keyring.json gets damaged. */
    private bool $hadKeyring = false;

    public function __construct(private readonly DashboardData $data)
    {
        $this->locked = $data->keyring !== null;
    }

    public function name(): string
    {
        return 'securenotes dashboard';
    }

    public function reason(): string
    {
        return 'Enter the password to open it.';
    }

    public function isProtected(): bool
    {
        $this->hadKeyring = $this->hadKeyring || $this->data->keyring !== null;

        return $this->data->keyring !== null || ($this->hadKeyring && $this->data->keyringDamaged);
    }

    public function isLocked(): bool
    {
        return $this->locked && $this->isProtected();
    }

    public function lock(): void
    {
        $this->locked = true;
    }

    public function partlyLocked(): string
    {
        return '';
    }

    public function refresh(): bool
    {
        return $this->data->tick();
    }

    public function labels(): array
    {
        return ['Keyring', 'Projects and spaces'];
    }

    public function plan(#[SensitiveParameter] ?string $typed, bool $hardware, Closure $suspend, #[SensitiveParameter] ?string $pin = null): UnlockPlan
    {
        $credentials = new UnlockCredentials($typed, $hardware);
        $usesKey = $this->usesKey($typed, $hardware);
        [$first, $second] = $this->labels();

        return new UnlockPlan(
            [
                new UnlockStep($first, fn (): string => match ($this->withKey(fn (): UnlockMethodType => $this->verify($credentials), $usesKey, $suspend, $pin)) {
                    UnlockMethodType::Password => 'password accepted',
                    UnlockMethodType::Recovery => 'recovery key accepted',
                    UnlockMethodType::Fido2 => 'security key accepted',
                    UnlockMethodType::PasswordFido2 => 'password and security key accepted',
                }),
                new UnlockStep($second, function (): string {
                    $this->data->reload();
                    $this->data->tick();
                    throw_if($this->data->problem !== null, UnlockFailed::class, 'The projects and spaces cannot be read: '.$this->data->problem);

                    return $this->count(count($this->data->projects()), 'project').', '.$this->count(count($this->data->spaces()), 'space');
                }),
            ],
            function (): void {
                $this->locked = false;
            },
            // The keyring was wiped in the first stage: there is nothing else to undo.
            fn () => null,
            $usesKey,
        );
    }

    private function verify(UnlockCredentials $credentials): UnlockMethodType
    {
        throw_if($this->data->keyringDamaged, UnlockFailed::class, 'keyring.json cannot be read. Put back a copy of the file from a backup.');
        throw_if($this->data->keyring === null, UnlockFailed::class, 'There is no keyring any more.');
        $store = KeyringStore::inMemory(resolve(ContainerPaths::class), KeyringConfig::fromArray($this->data->keyring));
        $type = (new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), resolve(CryptoService::class)))->verify($credentials);
        KeyringCheck::report($this->data->backend, $store->get());

        return $type;
    }

    private function count(int $number, string $what): string
    {
        return "{$number} {$what}".($number === 1 ? '' : 's');
    }

    private function records(): ?EncryptionConfig
    {
        try {
            return $this->data->keyring === null ? null : KeyringConfig::fromArray($this->data->keyring)->encryption;
        } catch (Throwable) {
            return null;
        }
    }
}
