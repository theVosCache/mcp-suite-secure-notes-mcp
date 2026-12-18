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
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Exceptions\HardwareKeyUnavailable;
use App\SecureNotes\Exceptions\InvalidCredentials;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\Lock\LockGate;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The dashboard's screen lock (as mdvrc's): it opens with the keyring password, a recovery key or a security key,
 * checked in this process on a copy of the keyring (unlocked and wiped at once), and holds nothing. Without a keyring
 * there is nothing to lock. It stops someone at the keyboard; the files are protected on their own.
 */
final class KeyringGate implements LockGate
{
    private bool $locked;

    private Form $form;

    private string $reason = '';

    public function __construct(private readonly DashboardData $data)
    {
        $this->locked = $data->keyring !== null;
        $this->form = $this->newForm();
    }

    public function isProtected(): bool
    {
        return $this->data->keyring !== null;
    }

    public function isLocked(): bool
    {
        return $this->locked && $this->isProtected();
    }

    public function lock(): void
    {
        $this->locked = true;
        $this->form = $this->newForm();
    }

    public function partlyLocked(): string
    {
        return '';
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
                Theme::pane('Locked', Theme::text($this->reason === '' ? 'The dashboard is locked.' : $this->reason, $this->reason === '' ? Theme::muted() : Theme::notice())),
                $this->form->build(),
            );
    }

    public function handle(object $event): TickResult
    {
        if ($this->form->handle($event) === Form::SUBMIT) {
            $typed = $this->form->value('password');
            $this->form->clearSecrets();
            $this->verify($typed);
            $this->form = $this->newForm();
        }

        return TickResult::Redraw;
    }

    public function tick(): TickResult
    {
        return $this->data->tick() ? TickResult::Redraw : TickResult::Idle;
    }

    public function hint(): string
    {
        return 'The keyring password or recovery key, then Enter · Enter on an empty field uses a security key · Esc Esc quits';
    }

    private function verify(string $typed): void
    {
        if (! is_array($this->data->keyring)) {
            $this->locked = false;

            return;
        }
        $store = KeyringStore::inMemory(resolve(ContainerPaths::class), KeyringConfig::fromArray($this->data->keyring));
        $keyring = new Keyring($store, resolve(UnlockService::class), resolve(Keypairs::class), resolve(CryptoService::class));
        try {
            $keyring->verify($typed === '' ? UnlockCredentials::hardware() : UnlockCredentials::typed($typed));
            KeyringCheck::report($this->data->backend, $store->get());
            $this->locked = false;
            $this->reason = '';
        } catch (InvalidCredentials) {
            $this->reason = 'That did not open it. Try again.';
        } catch (KeyringUnavailable|HardwareKeyUnavailable $problem) {
            $this->reason = $problem->getMessage();
        } finally {
            if ($typed !== '') {
                sodium_memzero($typed);
            }
        }
    }

    private function newForm(): Form
    {
        return (new Form('Unlock the dashboard', 'The keyring password or a recovery key. Leave it empty and press Enter to use a security key.'))
            ->secret('password', 'Password');
    }
}
