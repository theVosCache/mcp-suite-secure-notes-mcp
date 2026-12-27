<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Client\KeyringEditor;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use App\SecureNotes\Tui\ListTab;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Form;

/**
 * The keyring: make it (c), or change its password (p). The work runs in this process on a copy of the keyring;
 * the service gets only the new records. Security keys are added with the CLI for now.
 */
final class SecurityTab extends ListTab
{
    public function __construct(private readonly DashboardData $dashboard)
    {
        parent::__construct($dashboard);
    }

    public function title(): string
    {
        return 'Security';
    }

    protected function listTitle(): string
    {
        return 'Keyring';
    }

    protected function detailTitle(): string
    {
        return 'Keyring';
    }

    protected function items(): array
    {
        return [match (true) {
            $this->dashboard->keyringDamaged => 'Keyring (cannot be read)',
            $this->dashboard->keyring === null => 'No keyring yet',
            default => 'Keyring ('.$this->dashboard->policy.')',
        }];
    }

    protected function detail(): string
    {
        if ($this->dashboard->keyringDamaged) {
            return 'keyring.json cannot be read, so nothing here can change it. Put back a copy of the file from a backup.';
        }

        return $this->dashboard->keyring === null
            ? "There is no keyring yet. c makes one: one password for every project and space on it.\nA recovery key is shown once."
            : "Unlocks with: {$this->dashboard->policy}.\np changes the password (no project or space is touched).";
    }

    protected function keys(): string
    {
        if ($this->dashboard->keyringDamaged) {
            return 'Tab next tab';
        }

        return $this->dashboard->keyring === null ? 'c make the keyring · Tab next tab' : 'p change the password · Tab next tab';
    }

    protected function key(string $char): void
    {
        $editor = new KeyringEditor($this->dashboard->backend);
        match (true) {
            $char === 'c' && $this->dashboard->keyring === null && ! $this->dashboard->keyringDamaged => $this->openForm(
                (new Form('Make the keyring', 'At least 8 characters. The recovery key is shown once.'))->secret('password', 'Password')->secret('again', 'Once more'),
                function (Form $form) use ($editor): bool {
                    [$password, $again] = [$form->value('password'), $form->value('again')];
                    $form->clearSecrets();
                    if ($password !== $again) {
                        $this->dashboard->message->set('The two passwords differ.', true);

                        return false;
                    }
                    try {
                        $new = $editor->prepare($password);
                    } catch (InvalidArgumentException|RuntimeException|ServiceError $problem) {
                        $this->dashboard->message->set($problem->getMessage(), true);

                        return false;
                    } finally {
                        sodium_memzero($password);
                        sodium_memzero($again);
                    }
                    $this->showRecoveryKey($new['recovery_key'], fn (): bool => $this->make($new['make']));

                    return true;
                },
            ),
            $char === 'p' && $this->dashboard->keyring !== null => $this->openForm(
                (new Form('Change the keyring password', 'The current password or the recovery key, then the new one twice.'))
                    ->secret('current', 'Current')->secret('password', 'New password')->secret('again', 'Once more'),
                function (Form $form) use ($editor): bool {
                    [$current, $password, $again] = [$form->value('current'), $form->value('password'), $form->value('again')];
                    $form->clearSecrets();
                    if ($password !== $again) {
                        $this->dashboard->message->set('The two new passwords differ.', true);

                        return false;
                    }
                    try {
                        $editor->changePassword(UnlockCredentials::typed($current), $password);
                    } catch (InvalidCredentials) {
                        $this->dashboard->message->set('The current password is not right.', true);

                        return false;
                    } catch (InvalidArgumentException|KeyringUnavailable|HardwareKeyUnavailable|RuntimeException|ServiceError $problem) {
                        $this->dashboard->message->set($problem->getMessage(), true);

                        return false;
                    } finally {
                        sodium_memzero($current);
                        sodium_memzero($password);
                        sodium_memzero($again);
                    }
                    $this->dashboard->message->set('The keyring password is changed.');
                    $this->dashboard->reload();

                    return true;
                },
            ),
            default => null,
        };
    }

    /**
     * @param  Closure(): void  $make  stores the new keyring
     */
    private function make(Closure $make): bool
    {
        try {
            $make();
        } catch (RuntimeException|ServiceError $problem) {
            $this->dashboard->message->set($problem->getMessage(), true);
            $this->dashboard->reload();

            return false;
        }
        $this->dashboard->message->set('The keyring is made.');
        $this->dashboard->reload();

        return true;
    }
}
