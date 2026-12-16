<?php

declare(strict_types=1);

namespace App\Tui\Viewer;

use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The container at a glance: what it is, how it is protected, its linked spaces, what waits for review, and the AI
 * calls that waited for an unlock.
 */
final class OverviewTab implements Tab
{
    private int $seen = -1;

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
        $lines[] = 'AI calls that waited for an unlock';
        foreach ($this->data->held === [] ? ['  none'] : $this->data->held as $held) {
            $lines[] = '  '.trim($held);
        }

        return Theme::pane($this->data->name(), Theme::text(implode("\n", $lines)));
    }

    public function handle(object $event): void
    {
        $this->data->activity();
    }

    public function isEditing(): bool
    {
        return false;
    }

    public function hint(): string
    {
        return 'Tab next tab · Esc lock · Esc Esc quit (locks this container in the service)';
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
