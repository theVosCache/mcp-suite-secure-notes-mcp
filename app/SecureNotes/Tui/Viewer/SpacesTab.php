<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Data\EncryptionConfig;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Tui\Format;
use App\SecureNotes\Tui\Lock\UnlocksWithRecords;
use Closure;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\TakesEscape;
use TheVosCache\McpSuite\Tui\TickResult;
use Throwable;

/**
 * The spaces linked to this project, with their link (read or write) and how each opens. Enter opens a space's notes
 * inside this tab; a locked one first asks for its password, the keyring's, a recovery key, or (empty) a security key.
 * Esc goes back to the list; Tab still switches tabs, and the notes are still open when the user comes back. A space
 * another project's viewer has unlocked is used without its password (decision 16).
 */
final class SpacesTab extends ViewerListTab implements TakesEscape
{
    use UnlocksWithRecords {
        policy as private;
        asksForPin as private;
    }

    /** The space whose notes are shown, and the tab that shows them. */
    private ?string $open = null;

    private ?NotesTab $notes = null;

    /**
     * @param  Closure(Closure, ?string): mixed  $suspend  runs work on the normal terminal (a security key)
     */
    public function __construct(ViewerData $viewer, private readonly Closure $suspend)
    {
        parent::__construct($viewer);
    }

    public function title(): string
    {
        return 'Spaces';
    }

    public function takesEscape(): bool
    {
        return $this->notes instanceof NotesTab;
    }

    public function handle(object $event): void
    {
        if (! $this->notes instanceof NotesTab) {
            parent::handle($event);
        } elseif (! $this->notes->isEditing() && $event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
            $this->activity();
            $this->close();
        } else {
            $this->notes->handle($event);
        }
    }

    public function build(): Widget
    {
        return $this->notes?->build() ?? parent::build();
    }

    public function isEditing(): bool
    {
        return $this->notes?->isEditing() ?? parent::isEditing();
    }

    public function hint(): string
    {
        return match (true) {
            $this->notes instanceof NotesTab => ($this->notes->isEditing() ? '' : 'Esc back to the spaces. ').$this->notes->hint(),
            parent::isEditing() => 'Enter unlocks (empty: security key). Esc cancels.',
            default => parent::hint(),
        };
    }

    public function tick(): TickResult
    {
        $result = parent::tick();
        if ($this->open !== null && ($this->viewer->space($this->open)['locked'] ?? true)) {
            // Unlinked or locked meanwhile: back to the list.
            $this->viewer->message->set(($this->viewer->space($this->open) === null
                ? "The space '{$this->open}' is no longer linked to this project, so its notes were closed."
                : "The space '{$this->open}' was locked, so its notes were closed.")
                .($this->notes?->isEditing() ? ' What you were typing was not saved.' : ''), true);
            $this->close();

            return TickResult::Redraw;
        }

        return $this->notes?->tick() === TickResult::Redraw ? TickResult::Redraw : $result;
    }

    protected function listTitle(): string
    {
        return 'Linked spaces';
    }

    protected function listWidth(): int
    {
        return 40;
    }

    protected function detailTitle(): string
    {
        $space = $this->space();

        return $space === null ? 'Spaces' : 'Space '.$space['name'];
    }

    protected function empty(): string
    {
        return "No spaces are linked to this project.\n\nLink one in the Settings tab.";
    }

    protected function emptyDetail(): string
    {
        return "A space holds knowledge shared by several projects, such as coding standards or how a platform works. This project reads its linked spaces here and gives them to AIs along with its own notes.\n\nLink a space in the Settings tab.";
    }

    protected function items(): array
    {
        $spaces = $this->viewer->spaces();
        $width = min(24, max([0, ...array_map(fn (array $space): int => mb_strwidth((string) $space['name']), $spaces)]));

        // The mode and the lock first: a long name may push the rest out of a narrow list.
        return array_map(fn (array $space): string => str_pad((string) $space['mode'], 5).' '.($space['locked'] ? '🔒' : '  ').' '
            .Format::column((string) $space['name'], $width).'  '.$this->access($space), $spaces);
    }

    protected function itemKeys(): array
    {
        return array_map(fn (array $space): string => "slug:{$space['slug']}", $this->viewer->spaces());
    }

    protected function detail(): string
    {
        $space = $this->space();
        if ($space === null) {
            return '';
        }
        $writes = $space['mode'] === 'write';
        $lines = [
            'Link: '.$space['mode'].($writes ? ' (this project and its AIs may change its notes)' : ' (this project and its AIs may only read it)'),
            'Access: '.$this->access($space),
        ];
        if ($space['locked']) {
            $lines[] = "\nPress Enter to unlock it: ".($space['config']['protection'] === 'keyring' ? 'with the keyring password, the recovery key or a security key.' : 'with its own password, its recovery key or a security key.');
        } else {
            $lines[] = 'Notes: '.count($this->viewer->spaceNotes((string) $space['slug']));
            $lines[] = "\nPress Enter to read its notes".($writes ? ' and change them.' : '.');
        }
        $lines[] = "\nThe link mode is changed in Settings.";

        return implode("\n", $lines);
    }

    protected function keys(): string
    {
        return $this->viewer->spaces() === []
            ? 'No linked spaces. Link one in Settings.'
            : 'Up/Down select a space. Enter opens its notes (unlocks it first when needed).';
    }

    protected function codedKey(KeyCode $code): void
    {
        $space = $this->space();
        if ($space === null || ! in_array($code, [KeyCode::Enter, KeyCode::Right], true)) {
            return;
        }
        if (! $space['locked']) {
            $this->show((string) $space['slug']);

            return;
        }
        $keyring = $space['config']['protection'] === 'keyring';
        $this->openForm(
            (new Form("Unlock '{$space['name']}'", ($this->records()?->keys() ?? []) === [] ? '' : 'Leave the field empty to use a security key.'))
                ->secret('password', $keyring ? 'Keyring password or recovery key' : 'Its password or recovery key'),
            fn (Form $form): bool => $this->unlock($form, $space),
        );
    }

    /**
     * @param  array<string, mixed>  $space
     */
    private function unlock(Form $form, array $space): bool
    {
        $typed = $form->value('password');
        $form->clearSecrets();
        $hardware = $typed === '' && ($this->records()?->keys() ?? []) !== [];
        $credentials = $hardware ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed);
        $work = fn (): array => $this->viewer->unlocker->unlockSpace((string) $space['slug'], $credentials);
        try {
            $this->usesKey($typed, $hardware)
                // On the normal terminal also for a touch alone: this screen cannot say that it waits for one.
                ? ($this->suspend)(fn () => $this->withKey($work, false, $this->suspend, null), 'Touch your security key when it blinks. Enter its PIN if asked.')
                : $this->withKey($work, false, $this->suspend, null);
        } catch (RuntimeException $problem) {
            $this->viewer->message->set('Could not unlock it: '.$problem->getMessage(), true);

            return false;
        } finally {
            unset($credentials, $work);
            if ($typed !== '') {
                sodium_memzero($typed);
            }
        }
        $this->viewer->reload();
        $this->viewer->tick();
        $this->viewer->message->set("Unlocked '{$space['name']}'.");
        $this->show((string) $space['slug']);

        return true;
    }

    private function show(string $slug): void
    {
        $this->open = $slug;
        $this->notes = new NotesTab($this->viewer, $slug);
    }

    private function close(): void
    {
        $this->open = null;
        $this->notes = null;
    }

    /**
     * @param  array<string, mixed>  $space
     */
    private function access(array $space): string
    {
        $keyring = $space['config']['protection'] === 'keyring';

        return match (true) {
            $space['config']['protection'] === 'none' => 'no password',
            $space['locked'] => $keyring ? 'locked, opens with the keyring' : 'locked, needs its own password',
            default => $keyring ? 'opened with the keyring' : 'unlocked with its own password',
        };
    }

    /**
     * The unlock records the typed secret is checked against: the keyring's for a keyring space, or the space's own.
     */
    private function records(): ?EncryptionConfig
    {
        $config = $this->space()['config'] ?? [];
        try {
            if (($config['protection'] ?? null) === 'own') {
                return EncryptionConfig::fromArray($config['encryption']);
            }
            $keyring = ($config['protection'] ?? null) === 'keyring' ? $this->viewer->backend->call('keyring.get')['keyring'] : null;

            return $keyring === null ? null : KeyringConfig::fromArray($keyring)->encryption;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function space(): ?array
    {
        return $this->viewer->spaces()[$this->selected] ?? null;
    }
}
