<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Form;

/**
 * The spaces linked to this project, with their link (read or write) and whether they are unlocked. A space shared
 * with another project that is already unlocked is used without its password (decision 16). u unlocks a locked one
 * with its own password, the keyring's, a recovery key, or (empty) a security key.
 */
final class SpacesTab extends ViewerListTab
{
    public function title(): string
    {
        return 'Spaces';
    }

    protected function listTitle(): string
    {
        return 'Linked spaces';
    }

    protected function detailTitle(): string
    {
        return (string) ($this->space()['name'] ?? 'Space');
    }

    protected function empty(): string
    {
        return 'No spaces are linked to this project (link one in the dashboard or with `securenotes link`).';
    }

    protected function items(): array
    {
        return array_map(fn (array $space): string => sprintf('%-20s %-5s %s', $space['slug'], $space['mode'], $space['locked'] ? 'locked' : 'unlocked'), $this->viewer->spaces());
    }

    protected function detail(): string
    {
        $space = $this->space();
        $protection = $space['config']['protection'] ?? 'none';

        return implode("\n", [
            "Name        {$space['name']}",
            'Link        '.($space['mode'] === 'write' ? 'read and write' : 'read only'),
            'Protection  '.match ($protection) {
                'keyring' => 'the keyring',
                'own' => 'its own password',
                default => 'none',
            },
            'State       '.($space['locked'] ? 'locked (u unlocks it)' : 'unlocked'),
        ]);
    }

    protected function keys(): string
    {
        return '↑↓ choose · u unlock a locked space · Tab next tab · Esc lock';
    }

    protected function key(string $char): void
    {
        $space = $this->space();
        if ($char !== 'u' || $space === [] || ! $space['locked']) {
            return;
        }
        $this->openForm(
            (new Form("Unlock {$space['name']}", 'Its own password (or the keyring\'s), or a recovery key. Empty: a security key.'))->secret('password', 'Password'),
            function (Form $form) use ($space): bool {
                $typed = $form->value('password');
                $form->clearSecrets();
                try {
                    $this->viewer->unlocker->unlockSpace($space['slug'], $typed === '' ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed));
                    $this->data->message->set("Unlocked {$space['name']}.");
                } catch (InvalidCredentials) {
                    $this->data->message->set('That did not open it.', true);

                    return false;
                } catch (KeyringUnavailable|HardwareKeyUnavailable|ServiceError|RuntimeException $problem) {
                    $this->data->message->set($problem->getMessage(), true);

                    return false;
                } finally {
                    if ($typed !== '') {
                        sodium_memzero($typed);
                    }
                }
                $this->data->reload();

                return true;
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function space(): array
    {
        return $this->viewer->spaces()[$this->selected] ?? [];
    }
}
