<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\Lock\LockGate;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The lock screen of a container TUI (decision 4): the password (the keyring's, or the container's own), the
 * recovery key, or empty for a security key. It unlocks in this process and hands the keys to the service sealed;
 * what was typed is wiped right after. Locking wipes the keys in the service.
 */
final class ContainerGate implements LockGate
{
    private Form $form;

    private string $reason = '';

    private int $seen = -1;

    public function __construct(private readonly ViewerData $data)
    {
        $this->form = $this->newForm();
    }

    /**
     * Something to lock: the container itself, or (a plain project) an encrypted linked space this TUI has open.
     */
    public function isProtected(): bool
    {
        if ($this->data->isEncrypted()) {
            return true;
        }
        foreach ($this->data->spaces() as $space) {
            if (($space['config']['protection'] ?? 'none') !== 'none' && ! $space['locked']) {
                return true;
            }
        }

        return false;
    }

    public function isLocked(): bool
    {
        return $this->data->isEncrypted() && $this->data->isLocked();
    }

    public function lock(): void
    {
        try {
            $this->data->unlocker->lock();
        } catch (ServiceError|RuntimeException $problem) {
            $this->data->message->set($problem->getMessage(), true);
        }
        $this->form = $this->newForm();
        $this->data->reload();
        $this->data->tick();
    }

    /**
     * A plain project stays open when it locks: only the spaces it held are let go (a space another TUI holds stays
     * unlocked there).
     */
    public function partlyLocked(): string
    {
        return 'The linked spaces this screen had open were let go.';
    }

    public function isBusy(): bool
    {
        return false;
    }

    public function hasInput(): bool
    {
        return $this->form->value('password') !== '';
    }

    public function setReason(string $reason): void
    {
        $this->reason = $reason;
    }

    public function build(): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(3), Constraint::min(6))
            ->widgets(
                Theme::pane('Locked', Theme::text($this->reason === '' ? "{$this->data->kind} {$this->data->name()} is locked." : $this->reason, $this->reason === '' ? Theme::muted() : Theme::notice())),
                $this->form->build(),
            );
    }

    public function handle(object $event): TickResult
    {
        $result = $this->form->handle($event);
        if ($result === Form::SUBMIT) {
            $this->unlock($this->form->value('password'));
        }

        return TickResult::Redraw;
    }

    public function tick(): TickResult
    {
        $this->data->tick();
        if ($this->seen !== $this->data->version) {
            $this->seen = $this->data->version;

            return TickResult::Redraw;
        }

        return TickResult::Idle;
    }

    public function hint(): string
    {
        return 'Type the password or recovery key and press Enter · Enter on an empty field uses a security key · Esc Esc quits';
    }

    private function unlock(string $typed): void
    {
        $credentials = $typed === '' ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed);
        try {
            $this->data->unlocker->unlock($credentials);
            $this->reason = '';
        } catch (InvalidCredentials) {
            $this->reason = 'That did not open it. Try again.';
        } catch (KeyringUnavailable|HardwareKeyUnavailable|ServiceError|RuntimeException $problem) {
            $this->reason = $problem->getMessage();
        } finally {
            $this->form->clearSecrets();
            if ($typed !== '') {
                sodium_memzero($typed);
            }
        }
        $this->form = $this->newForm();
        $this->data->reload();
        $this->data->tick();
    }

    private function newForm(): Form
    {
        return (new Form("Unlock {$this->data->kind} {$this->data->name()}", 'The keyring password (or its own password), or a recovery key. Leave it empty and press Enter to use a security key.'))
            ->secret('password', 'Password');
    }
}
