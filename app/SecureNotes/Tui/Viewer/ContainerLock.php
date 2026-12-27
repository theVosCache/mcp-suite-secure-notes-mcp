<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Tui\Lock\UnlocksWithRecords;
use Closure;
use RuntimeException;
use SensitiveParameter;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Lock\Lockable;
use TheVosCache\McpSuite\Tui\Lock\UnlockFailed;
use TheVosCache\McpSuite\Tui\Lock\UnlockPlan;
use TheVosCache\McpSuite\Tui\Lock\UnlockStep;
use Throwable;

/**
 * Locks a project or space viewer (decision 4): the password (the keyring's, or the container's own), the recovery key
 * or a security key unlocks in this process and the keys go to the service sealed; nothing unlocked stays here.
 * Locking wipes the keys in the service.
 */
final readonly class ContainerLock implements Lockable
{
    use UnlocksWithRecords;

    /** How soon an idle viewer asks again after the service refused to lock it. */
    private const int RETRY_SECONDS = 60;

    public function __construct(private ViewerData $data, private int $idleLockSeconds) {}

    public function name(): string
    {
        return $this->data->title();
    }

    public function reason(): string
    {
        if ($this->data->unsureChange !== null) {
            return $this->unsureChange($this->data->unsureChange['target']);
        }
        $minutes = max(1, intdiv($this->idleLockSeconds, 60));

        return match ($this->data->lockedBy) {
            'idle' => "The service locked it after {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').' without activity.',
            'lock' => 'Locked from outside this viewer (securenotes lock, or the dashboard).',
            'stopping', 'connection' => 'The service stopped or restarted, and wiped every key.',
            default => $this->usesKeyring()
                ? 'Enter the keyring password or the recovery key, or use your security key.'
                : 'Enter its password or recovery key, or use your security key.',
        };
    }

    /**
     * What became of a protection change whose answer got lost: it decides which password opens this screen.
     */
    private function unsureChange(Protection $target): string
    {
        $new = $target === Protection::Own ? 'the new password, or the recovery key you wrote down' : 'the keyring password or its recovery key';

        return match ($this->data->isChangeMade()) {
            true => "The answer got lost, but the protection was changed to {$target->label()}. Enter {$new}.",
            false => "The protection was not changed to {$target->label()}. It opens as before.",
            null => "The connection was lost while the protection was changed to {$target->label()}. "
                .($target === Protection::None ? 'When the service answers, it opens by itself if that was done.' : "If the old password fails, try {$new}."),
        };
    }

    /**
     * Something to lock: the container itself, or (a plain project) an encrypted linked space this TUI has open.
     */
    public function isProtected(): bool
    {
        return $this->data->isEncrypted() || $this->openSpaces() !== [];
    }

    public function isLocked(): bool
    {
        return $this->data->isEncrypted() && $this->data->isLocked();
    }

    public function lock(): void
    {
        try {
            $this->data->unlocker->lock();
            $this->data->lockProblem = null;
        } catch (ServiceError|RuntimeException $problem) {
            $this->data->lockProblem = $problem->getMessage();
            $this->data->message->set($problem->getMessage(), true);
        }
        $lockedBy = $this->data->lockedBy;
        $this->data->reload();
        $this->data->tick();
        // The service's event about this lock is not a lock from outside.
        $this->data->lockedBy = $lockedBy;
        if (! $this->isLocked()) {
            $this->data->stayedOpenAt = microtime(true) - ($this->data->lockProblem === null ? 0 : max(0, $this->idleLockSeconds - self::RETRY_SECONDS));
        }
    }

    /**
     * What stays open when it locks: a plain project itself, and a space another viewer holds too.
     */
    public function partlyLocked(): string
    {
        if ($this->data->lockProblem !== null) {
            return 'That failed, and it is still open: '.$this->data->lockProblem;
        }
        if ($this->data->isEncrypted()) {
            return $this->data->title().' stays open, because another viewer has it open too. Its code ended.';
        }
        $open = array_column($this->openSpaces(), 'name');

        return $open === []
            ? 'The linked spaces this screen had open were let go.'
            : 'Still open, because another viewer has it open too: '.implode(', ', $open).'.';
    }

    public function refresh(): bool
    {
        return $this->data->tick();
    }

    public function labels(): array
    {
        return [$this->usesKeyring() ? 'Keyring' : 'Password', 'Notes'];
    }

    public function plan(#[SensitiveParameter] ?string $typed, bool $hardware, Closure $suspend, #[SensitiveParameter] ?string $pin = null): UnlockPlan
    {
        $credentials = new UnlockCredentials($typed, $hardware);
        $usesKey = $this->usesKey($typed, $hardware);
        [$first, $second] = $this->labels();

        return new UnlockPlan(
            [
                new UnlockStep($first, function () use ($credentials, $usesKey, $suspend, $pin): string {
                    $this->withKey(fn (): array => $this->data->unlocker->unlock($credentials), $usesKey, $suspend, $pin);

                    return 'unlocked, and wiped again';
                }),
                new UnlockStep($second, function (): string {
                    $this->data->reload();
                    $this->data->tick();
                    throw_if($this->data->problem !== null, UnlockFailed::class, 'The notes cannot be read: '.$this->data->problem);
                    throw_if($this->isLocked(), UnlockFailed::class, 'It was locked again. Try once more.');
                    $count = count($this->data->notes());

                    return $count.' '.($count === 1 ? 'note' : 'notes');
                }),
            ],
            function (): void {
                $this->data->lockedBy = null;
            },
            // A failed later stage leaves nothing open in the service.
            $this->lock(...),
            $usesKey,
        );
    }

    /**
     * @return list<array<string, mixed>> the encrypted linked spaces that are unlocked
     */
    private function openSpaces(): array
    {
        return array_values(array_filter(
            $this->data->spaces(),
            fn (array $space): bool => ($space['config']['protection'] ?? 'none') !== 'none' && ! $space['locked'],
        ));
    }

    private function usesKeyring(): bool
    {
        return $this->data->protection() === 'keyring';
    }

    private function records(): ?EncryptionConfig
    {
        try {
            return match ($this->data->protection()) {
                'keyring' => $this->data->keyring === null ? null : KeyringConfig::fromArray($this->data->keyring)->encryption,
                'own' => EncryptionConfig::fromArray($this->data->opened['container']['config']['encryption']),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }
}
