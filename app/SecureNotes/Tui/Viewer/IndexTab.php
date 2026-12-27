<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Note;
use App\SecureNotes\Support\AiJson;
use App\SecureNotes\Tui\ShownText;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\ScrollablePreview;
use TheVosCache\McpSuite\Tui\Tab;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * The notes index exactly as AIs read it with notes_index: readable, or (r) as the raw JSON they receive.
 */
final class IndexTab implements Tab
{
    private readonly MarkdownRenderer $markdown;

    private readonly ScrollablePreview $preview;

    private bool $raw = false;

    private int $seen = -1;

    public function __construct(private readonly ViewerData $viewer)
    {
        $this->markdown = new MarkdownRenderer;
        $this->preview = new ScrollablePreview;
    }

    public function title(): string
    {
        return 'Notes Index';
    }

    public function build(): Widget
    {
        $count = array_sum(array_map(fn (array $group): int => count($group['notes'] ?? []), $this->groups()));
        $key = $this->raw ? 'raw' : 'readable';

        return $this->preview->widget(
            function (int $total, int $height, int $scroll) use ($count): string {
                $position = ScrollablePreview::position($total, $height, $scroll);

                return "What AIs read with notes_index ({$count} ".($count === 1 ? 'note' : 'notes').')'.($this->raw ? ' · raw JSON' : '').($position === '' ? '' : ' · '.$position);
            },
            $key,
            $key.'|'.$this->viewer->version,
            fn (int $width): array => $this->raw ? $this->rawLines($width) : $this->readable($width),
        );
    }

    public function handle(object $event): void
    {
        $this->viewer->activity();
        if ($this->preview->wheel($event)) {
            return;
        }
        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) === 0 && $event->char === 'r') {
            $this->raw = ! $this->raw;
        }
        if ($event instanceof CodedKeyEvent) {
            match ($event->code) {
                KeyCode::Up => $this->preview->scroll(-1),
                KeyCode::Down => $this->preview->scroll(1),
                KeyCode::PageUp => $this->preview->page(-1),
                KeyCode::PageDown => $this->preview->page(1),
                KeyCode::Home => $this->preview->top(),
                KeyCode::End => $this->preview->bottom(),
                default => null,
            };
        }
    }

    public function isEditing(): bool
    {
        return false;
    }

    public function hint(): string
    {
        return ($this->raw ? 'r shows it readable.' : 'r shows the raw JSON an AI gets.').' Up/Down, PgUp/PgDn scroll.';
    }

    public function tick(): TickResult
    {
        $this->viewer->tick();
        if ($this->seen === $this->viewer->version) {
            return TickResult::Idle;
        }
        $this->seen = $this->viewer->version;

        return TickResult::Redraw;
    }

    /**
     * The container's own notes, then (for a project) every linked space.
     *
     * @return list<array<string, mixed>>
     */
    private function groups(): array
    {
        $own = $this->viewer->index[$this->viewer->kind] ?? null;

        return $own === null ? [] : [$own, ...array_values($this->viewer->index['spaces'] ?? [])];
    }

    /**
     * @return list<Line>
     */
    private function readable(int $width): array
    {
        $groups = $this->groups();
        if (! $this->viewer->isProject()) {
            $notes = $groups[0]['notes'] ?? [];

            return $notes === []
                ? $this->markdown->plain("The index is empty.\n\nEvery note an AI (or you) writes appears here with its path and summary, the way other AIs see it before they fetch a note.", $width)
                : $this->entryLines($notes, $width);
        }
        $lines = [];
        foreach ($groups as $index => $group) {
            $locked = $group['locked'] ?? false;
            $heading = $index === 0
                ? 'Project '.$group['name']
                : "Space {$group['name']} ({$group['mode']} link".($locked ? ', locked: an AI with your code gets no notes until you unlock it in the Spaces tab' : '').')';
            array_push($lines, ...$this->markdown->plain('## '.$heading, $width, Theme::notice()->addModifier(Modifier::BOLD)), ...[Line::fromString('')]);
            if (! $locked) {
                array_push($lines, ...(($group['notes'] ?? []) === []
                    ? [...$this->markdown->plain('No notes.', $width, Theme::muted()), Line::fromString('')]
                    : $this->entryLines($group['notes'], $width)));
            }
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<Line>
     */
    private function entryLines(array $entries, int $width): array
    {
        $lines = [];
        foreach ($entries as $entry) {
            array_push(
                $lines,
                ...$this->markdown->plain((string) $entry['path'], $width, Theme::accent()->addModifier(Modifier::BOLD)),
                ...($entry['summary_is_excerpt']
                    ? $this->markdown->plain('No summary; AIs see the start of the text: '.$entry['summary'], $width, Theme::danger())
                    : $this->markdown->plain((string) $entry['summary'], $width)),
                ...($entry['format'] === Note::TABLE
                    ? $this->markdown->plain("Table · {$entry['row_count']} rows · columns: ".implode(', ', $entry['columns']), $width, Theme::notice())
                    : []),
                ...(isset($entry['unreviewed'])
                    ? $this->markdown->plain("Unreviewed ({$entry['unreviewed']} by {$entry['written_by']}): AIs are told to confirm it with you", $width, Theme::danger())
                    : []),
                ...(isset($entry['written_by_ai'])
                    ? $this->markdown->plain("Written by {$entry['written_by_ai']} (an AI), not changed by you since", $width, Theme::danger())
                    : []),
                ...$this->markdown->plain("id {$entry['id']} · updated ".substr((string) $entry['updated_at'], 0, 16), $width, Theme::muted()),
                ...[Line::fromString('')],
            );
        }

        return $lines;
    }

    /**
     * The JSON as sent, its indentation kept: long lines are cut at the width of the pane, not at words.
     *
     * @return list<Line>
     */
    private function rawLines(int $width): array
    {
        $lines = [];
        foreach (explode("\n", AiJson::encode($this->viewer->index)) as $line) {
            foreach (ShownText::cut($line, $width) as $part) {
                $lines[] = Line::fromString($part);
            }
        }

        return $lines;
    }
}
