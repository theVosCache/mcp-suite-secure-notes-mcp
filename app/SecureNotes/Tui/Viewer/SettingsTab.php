<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Client\ProtectionChange;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Tui\Format;
use App\SecureNotes\Tui\Lock\UnlocksWithRecords;
use Closure;
use InvalidArgumentException;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use TheVosCache\McpSuite\Tui\Form;
use Throwable;

/**
 * The settings of the open project: its name, its template, how it is protected, and the spaces it is linked to, with a
 * line of help for the selected row. Enter changes the row; d or Delete unlinks a space. Changing the protection first
 * asks for the current password again: an open screen is no proof of who sits at it.
 */
final class SettingsTab extends ViewerListTab
{
    use UnlocksWithRecords {
        policy as private;
        asksForPin as private;
    }

    /** Whose records withKey() looks at: the keyring's, or the project's own. */
    private Protection $asking = Protection::Keyring;

    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal (a security key)
     */
    public function __construct(ViewerData $viewer, private readonly Closure $suspend)
    {
        parent::__construct($viewer);
    }

    public function title(): string
    {
        return 'Settings';
    }

    protected function listTitle(): string
    {
        return 'Settings';
    }

    protected function detailTitle(): string
    {
        return 'About this setting';
    }

    protected function items(): array
    {
        return array_map(fn (array $row): string => Format::column($row['label'], 28).$row['value'], $this->settings());
    }

    protected function itemKeys(): array
    {
        return array_map(fn (array $row): string => "{$row['setting']}:{$row['space']}", $this->settings());
    }

    protected function detail(): string
    {
        return $this->current()['help'] ?? '';
    }

    protected function arrange(Widget $list, Widget $detail): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::min(6), Constraint::length(6))
            ->widgets($list, $detail);
    }

    protected function keys(): string
    {
        return 'Up/Down select. Enter changes the selected setting. d or Delete unlinks a space.';
    }

    protected function codedKey(KeyCode $code): void
    {
        $row = $this->current();
        if ($code === KeyCode::Delete) {
            $this->key('d');
        }
        if ($code !== KeyCode::Enter || $row === null) {
            return;
        }
        match ($row['setting']) {
            'name' => $this->openForm(
                (new Form('Rename the project', "Only the name that is shown changes. The folder keeps its name ({$this->viewer->slug}), so links and commands keep working."))
                    ->text('name', 'Name', $this->viewer->name(), 120),
                fn (Form $form): bool => $this->change('container.rename', ['kind' => 'project', 'slug' => $this->viewer->slug, 'name' => trim($form->value('name'))], "Renamed to '".trim($form->value('name'))."'."),
            ),
            'template' => $this->chooseTemplate(),
            'protection' => $this->chooseProtection(),
            'link' => $this->chooseSpace(),
            default => $this->toggle($row['space']),
        };
    }

    protected function key(string $char): void
    {
        $space = $this->viewer->space($this->current()['space'] ?? '');
        if ($char !== 'd' || $space === null) {
            return;
        }
        $this->ask('Unlink space', "Unlink '{$space['name']}' from this project? Its notes stay in the space.", 'Unlink', function () use ($space): void {
            $this->viewer->act('container.unlink', ['project' => $this->viewer->slug, 'space' => $space['slug']], "Unlinked '{$space['name']}'.");
        });
    }

    /**
     * @return list<array{setting: string, label: string, value: string, help: string, space: string}>
     */
    private function settings(): array
    {
        $rows = [
            ['setting' => 'name', 'label' => 'Name', 'value' => $this->viewer->name(), 'help' => "Enter renames the project. Only the name that is shown changes; the folder keeps its name ({$this->viewer->slug}), so links and commands keep working.", 'space' => ''],
            ['setting' => 'template', 'label' => 'Template', 'value' => (string) ($this->viewer->info['template']['name'] ?? 'none'), 'help' => 'Enter chooses another template. It decides which project info fields there are. A field the new template does not have stays while it is filled in. Templates are edited on the dashboard\'s Templates tab.', 'space' => ''],
            ['setting' => 'protection', 'label' => 'Protection', 'value' => Format::protection($this->viewer->protection()), 'help' => 'Enter changes how the project is encrypted: with the keyring, with its own password, or not at all. Every item is moved to a new key, and access tokens for this project end.', 'space' => ''],
        ];
        foreach ($this->viewer->spaces() as $space) {
            $rows[] = ['setting' => 'space', 'label' => 'Space: '.$space['name'], 'value' => (string) $space['mode'], 'help' => 'Enter switches between read and write; d or Delete unlinks it. Read lets this project read the space; write also lets it change the space, and so pass text to every other linked project and its AIs.', 'space' => (string) $space['slug']];
        }
        $rows[] = ['setting' => 'link', 'label' => 'Link a space', 'value' => '', 'help' => 'Enter links this project to another space.', 'space' => ''];

        return $rows;
    }

    /**
     * @return array{setting: string, label: string, value: string, help: string, space: string}|null
     */
    private function current(): ?array
    {
        return $this->settings()[$this->selected] ?? null;
    }

    private function toggle(string $slug): void
    {
        $space = $this->viewer->space($slug);
        if ($space === null) {
            return;
        }
        $mode = $space['mode'] === 'read' ? 'write' : 'read';
        $this->viewer->act('container.link.mode', ['project' => $this->viewer->slug, 'space' => $slug, 'mode' => $mode], "'{$space['name']}' is now linked {$mode}.");
    }

    private function chooseSpace(): void
    {
        $linked = array_column($this->viewer->spaces(), 'slug');
        $names = [];
        foreach ($this->read('container.list', 'containers') as $container) {
            if ($container['kind'] === 'space' && ! in_array($container['slug'], $linked, true)) {
                $names[(string) $container['slug']] = (string) $container['name'];
            }
        }
        if ($names === []) {
            $this->viewer->message->set('There is no other space to link.', true);

            return;
        }
        $this->openForm(
            (new Form('Link a space', 'Not linked yet: '.implode(', ', array_keys($names)).'. Read lets the project read the space. Write also lets it change the space, and so pass text to every other linked project and its AIs.'))
                ->text('space', 'Space slug', count($names) === 1 ? (string) array_key_first($names) : '')
                ->choice('mode', 'Access', ['read' => 'read', 'write' => 'write']),
            function (Form $form) use ($names): bool {
                $slug = trim($form->value('space'));

                return $this->change('container.link', ['project' => $this->viewer->slug, 'space' => $slug, 'mode' => $form->value('mode')], "Linked '".($names[$slug] ?? $slug)."' ({$form->value('mode')}).");
            },
        );
    }

    private function chooseTemplate(): void
    {
        $names = [];
        foreach ($this->read('template.list', 'templates') as $template) {
            $names[(string) $template['slug']] = (string) $template['name'];
        }
        $this->openForm(
            (new Form('Change the template', ($names === [] ? 'There are no templates.' : 'Templates: '.implode(', ', array_keys($names)).'.').' Leave it empty for none. What is filled in stays: a field the new template does not have stays while it holds something. The spaces a template names are not linked by this.'))
                ->text('template', 'Template slug', (string) ($this->viewer->info['template']['slug'] ?? '')),
            function (Form $form) use ($names): bool {
                $slug = trim($form->value('template'));

                return $this->change('container.template', ['slug' => $this->viewer->slug, 'template' => $slug === '' ? null : $slug], 'The template is now: '.($slug === '' ? 'none' : $names[$slug] ?? $slug).'.');
            },
        );
    }

    private function chooseProtection(): void
    {
        $now = $this->viewer->protection();
        $options = array_filter(['keyring' => 'keyring', 'own' => 'own password', 'none' => 'no password'], fn (string $value): bool => $value !== $now, ARRAY_FILTER_USE_KEY);
        $this->openForm(
            (new Form('Change the protection', "keyring: opens with the keyring password or a security key, no extra password.\nown password: its own password and recovery key; the keyring cannot open it.\nno password: plain files that anything on this computer can read."))
                ->choice('protection', 'New protection (Space or Left/Right changes it)', $options),
            function (Form $form): bool {
                $this->askPasswords(Protection::from($form->value('protection')));

                return true;
            },
        );
    }

    /**
     * What opens it now, what the keyring needs, and a new password: only the fields this change needs.
     */
    private function askPasswords(Protection $target): void
    {
        $now = Protection::from($this->viewer->protection());
        $form = new Form("Protect it with: {$target->label()}", match ($target) {
            Protection::None => 'Every note becomes a plain file that anything on this computer can read.',
            Protection::Own => 'The recovery key is shown next, before anything changes. Without it and the password the notes are lost.',
            Protection::Keyring => 'From then on it opens with the keyring.',
        });
        $keys = fn (): string => ($this->records()?->keys() ?? []) === [] ? '' : ' (empty: a security key)';
        if ($now->isEncrypted()) {
            $this->asking = $now;
            $form->secret('current', ($now === Protection::Keyring ? 'Keyring password or recovery key' : 'Its password or recovery key now').$keys());
        }
        // The service seals a new key only to a keyring that a client checked since it started.
        $checked = (bool) ($this->read('status', 'keyring')['checked'] ?? false);
        if ($target === Protection::Keyring && ! $checked) {
            $this->asking = Protection::Keyring;
            $form->secret('keyring', 'Keyring password or recovery key'.$keys());
        }
        if ($target === Protection::Own) {
            $form->secret('new', 'New password (at least 8 characters)')->secret('repeat', 'The same password again');
        }
        if (! $form->has('current') && ! $form->has('keyring') && ! $form->has('new')) {
            $this->protect($form, $target);

            return;
        }
        $this->openForm($form, fn (Form $filled): bool => $this->protect($filled, $target));
    }

    private function protect(Form $form, Protection $target): bool
    {
        $change = new ProtectionChange($this->viewer->backend);
        $typed = [];
        foreach (['current', 'keyring', 'new', 'repeat'] as $field) {
            $typed[$field] = $form->has($field) ? $form->value($field) : null;
        }
        $form->clearSecrets();
        try {
            throw_if($typed['new'] !== $typed['repeat'], InvalidArgumentException::class, 'The passwords do not match.');
            $config = ContainerConfig::fromArray($this->viewer->opened['container']['config']);
            if ($typed['current'] !== null) {
                $this->check($config->protection, $typed['current'], fn (UnlockCredentials $credentials) => $change->checkCurrent($config, $credentials));
            }
            if ($typed['keyring'] !== null) {
                $this->check(Protection::Keyring, $typed['keyring'], $change->checkKeyring(...));
            }
            if ($typed['new'] === null) {
                return $this->send($target, fn (): int => $change->to($config, $target));
            }
            $own = $change->toOwnPassword($config, (string) base64_decode((string) $this->viewer->opened['run_key'], true), $typed['new']);
        } catch (RuntimeException|InvalidArgumentException $problem) {
            $this->viewer->message->set($problem->getMessage(), true);

            return false;
        } finally {
            foreach ($typed as &$secret) {
                if ($secret !== null && $secret !== '') {
                    sodium_memzero($secret);
                }
            }
            unset($secret);
        }
        $this->showRecoveryKey($own['recovery_key'], fn (): bool => $this->send($target, fn (): int => $change->send($own['change']), $own['change']['encryption']));

        return true;
    }

    /**
     * Makes the change. When that fails, the service is asked what the protection is now: an answer can get lost after
     * the change was made, and a resent call is refused then.
     *
     * @param  Closure(): int  $change  gives how many access tokens ended with it
     * @param  array<string, mixed>|null  $encryption  the records it sends, for an own password
     */
    private function send(Protection $target, Closure $change, ?array $encryption = null): bool
    {
        $lost = $this->viewer->connectionsLost;
        try {
            $ended = $change();
        } catch (RuntimeException $problem) {
            $this->viewer->reload();
            // Also takes in a lost connection, which locks the screen and ends the code.
            $this->viewer->tick();
            $locked = $this->viewer->isEncrypted() && $this->viewer->isLocked();
            if ($locked || $this->viewer->problem !== null) {
                // The lock screen takes this one away; it says there what became of the change.
                $this->viewer->unsureChange = ['target' => $target, 'encryption' => $encryption];
            }
            if ($this->viewer->problem !== null) {
                // Closes the form: what it says may no longer be true.
                $this->ask('No answer from the service', "The protection may have been changed to {$target->label()} all the same."
                    .($target === Protection::Own ? ' If so, the new password opens the project, and the recovery key you wrote down.' : '')
                    ."\n\nLook at Protection in this tab when the service answers again.\n\n(".$problem->getMessage().')', 'OK', fn () => null);

                return true;
            }
            if ($locked) {
                return true;
            }
            if (! ProtectionChange::isMade($this->viewer->opened['container']['config'], $target, $encryption)) {
                $this->viewer->message->set('Nothing was changed: '.($this->viewer->connectionsLost > $lost ? 'the connection to the service was lost. Try again.' : $problem->getMessage()), true);

                return false;
            }
            $this->changed($target, '');

            return true;
        }
        $this->changed($target, $ended === 0 ? '' : Format::count($ended, 'access token').' ended: the old key opens nothing any more.');

        return true;
    }

    private function changed(Protection $target, string $more): void
    {
        $this->viewer->reload();
        $this->viewer->tick();
        $this->viewer->message->set(trim("The project now uses: {$target->label()}. {$more}"));
    }

    /**
     * Checks one typed secret, or the security key when the field was left empty.
     *
     * @param  Closure(UnlockCredentials): mixed  $check
     */
    private function check(Protection $whose, string $typed, Closure $check): void
    {
        $this->asking = $whose;
        $hardware = $typed === '' && ($this->records()?->keys() ?? []) !== [];
        $work = fn (): mixed => $check($hardware ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed));
        $this->usesKey($typed, $hardware)
            // On the normal terminal also for a touch alone: this screen cannot say that it waits for one.
            ? ($this->suspend)(fn () => $this->withKey($work, false, $this->suspend, null), 'Touch your security key when it blinks. Enter its PIN if asked.')
            : $this->withKey($work, false, $this->suspend, null);
    }

    /**
     * @return array<array-key, mixed> one part of an answer; empty (and said why) when the service refused
     */
    private function read(string $method, string $part): array
    {
        try {
            return (array) $this->viewer->backend->call($method)[$part];
        } catch (RuntimeException $problem) {
            $this->viewer->message->set($problem->getMessage(), true);

            return [];
        }
    }

    private function records(): ?EncryptionConfig
    {
        try {
            if ($this->asking === Protection::Own) {
                return EncryptionConfig::fromArray($this->viewer->opened['container']['config']['encryption']);
            }
            $keyring = $this->viewer->backend->call('keyring.get')['keyring'];

            return $keyring === null ? null : KeyringConfig::fromArray($keyring)->encryption;
        } catch (Throwable) {
            return null;
        }
    }
}
