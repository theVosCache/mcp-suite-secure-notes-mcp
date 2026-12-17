<?php

declare(strict_types=1);

namespace App\Tui\Viewer;

use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The container at a glance: what it is, how it is protected, its linked spaces, what waits for review, and the AI
 * sessions that use this viewer's code. Here the user hides the code (h), makes a new one (c) and drops a session (d);
 * both ask for the key a second time when sessions would be cut off.
 */
final class OverviewTab implements Tab
{
    private int $seen = -1;

    private int $selected = 0;

    /** The key pressed once that waits for its second press to confirm (c or d). */
    private ?string $armed = null;

    public function __construct(private readonly ViewerData $data) {}

    public function title(): string
    {
        return 'Overview';
    }

    public function build(): Widget
    {
        $config = $this->data->opened['container']['config'] ?? [];
        $index = $this->data->index;
        $notes = count($index['project']['notes'] ?? $index['space']['notes'] ?? []);
        $lines = [
            ucfirst($this->data->kind)."   {$this->data->name()} ({$this->data->slug})",
            'Protection  '.match ($config['protection'] ?? 'none') {
                'keyring' => 'the keyring',
                'own' => 'its own password',
                default => 'none (plain files)',
            },
            "Notes       {$notes}",
        ];
        if ($this->data->isProject()) {
            $lines[] = 'Review      '.count($this->data->review).' waiting';
            $lines[] = 'Template    '.($this->data->info['template']['name'] ?? 'none');
            $lines[] = '';
            $lines[] = 'Linked spaces';
            foreach ($this->data->spaces() as $space) {
                $lines[] = "  {$space['slug']} ({$space['mode']}".($space['locked'] ? ', locked' : '').')';
            }
        }
        $lines[] = '';
        $lines[] = 'AI sessions using this viewer\'s code';
        if ($this->data->unlocker->code === null) {
            $lines[] = '  There is no code'.($this->data->isLocked() && $this->data->isEncrypted() ? ' while it is locked.' : ': press c to make one.');
        }
        foreach ($this->data->sessions as $i => $session) {
            $mark = $i === $this->selected ? '▸ ' : '  ';
            $lines[] = "{$mark}{$session['client']} (says so itself) · since ".substr($session['since'], 11, 5).' · last call '.substr($session['last_call'], 11, 5);
        }
        if ($this->data->unlocker->code !== null && $this->data->sessions === []) {
            $lines[] = '  none';
        }

        return Theme::pane($this->data->name(), Theme::text(implode("\n", $lines)));
    }

    public function handle(object $event): void
    {
        $this->data->activity();
        $count = count($this->data->sessions);
        $this->selected = min($this->selected, max(0, $count - 1));
        if ($event instanceof CodedKeyEvent) {
            $this->armed = null;
            match ($event->code) {
                KeyCode::Up => $this->selected = max(0, $this->selected - 1),
                KeyCode::Down => $this->selected = min(max(0, $count - 1), $this->selected + 1),
                default => null,
            };

            return;
        }
        if (! $event instanceof CharKeyEvent) {
            return;
        }
        $key = strtolower($event->char);
        $armed = $this->armed;
        $this->armed = null;
        if ($key === 'h') {
            $this->data->toggleCode();
        }
        if ($key === 'c') {
            if ($count > 0 && $armed !== 'c') {
                $this->armed = 'c';
                $this->data->message->set("Press c again for a new code: the {$count} AI session(s) using this one lose their access.");

                return;
            }
            $this->data->renewCode();
        }
        if ($key === 'd' && $count > 0) {
            $session = $this->data->sessions[$this->selected];
            if ($armed !== 'd') {
                $this->armed = 'd';
                $this->data->message->set("Press d again to drop {$session['client']}: it no longer reaches this container.");

                return;
            }
            $this->data->dropSession($session['id']);
        }
    }

    public function isEditing(): bool
    {
        return false;
    }

    public function hint(): string
    {
        return 'h hide/show the code · c new code · ↑↓ d drop an AI session · Tab next tab · Esc lock · Esc Esc quit';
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
}
