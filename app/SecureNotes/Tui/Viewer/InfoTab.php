<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Tui\Format;
use Closure;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\Form;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\ScrollablePreview;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * The project info: the fields of its template with their values. e or Enter fills a field in: a text on one line, a long
 * text or a list (one item per line) in the editor, a table in the table editor; d or Delete empties it. An AI's request
 * to change the info is read in full first (v), and only from that view approved or denied.
 */
final class InfoTab extends ViewerListTab
{
    /** The AI request shown in full (its id): approving or denying happens only from this view. */
    private ?string $viewing = null;

    private readonly ScrollablePreview $preview;

    public function __construct(ViewerData $viewer)
    {
        parent::__construct($viewer);
        $this->preview = new ScrollablePreview;
    }

    public function title(): string
    {
        $waiting = count($this->viewer->infoRequests);

        return 'Project info'.($waiting === 0 ? '' : " ({$waiting})");
    }

    protected function listTitle(): string
    {
        return 'Fields ('.($this->viewer->info['template']['name'] ?? 'no template').')';
    }

    protected function detailTitle(): string
    {
        $field = $this->field();

        return $field === [] ? 'Project info' : $field['label'].' · '.InfoView::typeLabel($field).(isset($field['no_longer_in_template']) ? ' · no longer in the template' : '');
    }

    protected function empty(): string
    {
        return InfoView::noFields($this->viewer->info);
    }

    protected function items(): array
    {
        return array_values(array_map(
            fn (array $field): string => Format::column((string) $field['label'], 25).(InfoView::isEmpty($field) ? '·' : '✓'),
            $this->viewer->info['fields'] ?? [],
        ));
    }

    protected function detail(): string
    {
        return '';
    }

    protected function detailLines(): Closure
    {
        $field = $this->field();

        return fn (int $width): array => [...$this->requestLines($width), ...(new InfoView)->value($field, $width)];
    }

    /**
     * The AI requests that wait, above the field: they must not be missed.
     *
     * @return list<Line>
     */
    private function requestLines(int $width): array
    {
        if ($this->viewer->infoRequests === []) {
            return [];
        }
        $markdown = new MarkdownRenderer;
        $lines = $markdown->plain('AI requests (v reads the first in full, to approve or deny it):', $width, Theme::notice());
        foreach ($this->viewer->infoRequests as $request) {
            array_push($lines, ...$markdown->plain("{$request['client']} (says so itself): {$request['summary']}", $width));
        }

        return [...$lines, Line::fromString('')];
    }

    protected function keys(): string
    {
        return match (true) {
            $this->viewer->infoRequests !== [] => 'v (or a, r) reads the AI request in full. ',
            default => '',
        }.(($this->viewer->info['fields'] ?? []) === [] ? 'This project has no info fields.' : 'Up/Down select a field. e or Enter fills it in, d empties it. PgUp/PgDn scroll.');
    }

    protected function listWidth(): int
    {
        return 35;
    }

    protected function detailKey(): string
    {
        return (string) ($this->field()['key'] ?? '');
    }

    protected function codedKey(KeyCode $code): void
    {
        match ($code) {
            KeyCode::Enter => $this->key('e'),
            KeyCode::Delete => $this->key('d'),
            default => null,
        };
    }

    protected function key(string $char): void
    {
        $request = $this->viewer->infoRequests[0] ?? null;
        if ($request !== null && in_array($char, ['a', 'r', 'v'], true)) {
            // Every proposed value is shown in full first; a or r there decides.
            $this->viewing = $request['id'];
            $this->preview->top();
            $this->viewer->message->set('The whole change the AI asks for: a approves, r denies, Esc closes.');

            return;
        }
        $field = $this->field();
        if ($field === []) {
            return;
        }
        if ($char === 'd' && ! InfoView::isEmpty($field)) {
            $this->ask('Clear field', "Empty '{$field['label']}'?".(isset($field['no_longer_in_template']) ? ' The template no longer has it, so it disappears.' : ''), 'Clear', function () use ($field): void {
                $this->save($field, null);
            });
        }
        if ($char !== 'e') {
            return;
        }
        match ($field['type']) {
            'text' => $this->openForm(
                (new Form((string) $field['label'], 'One line.'))->text('value', $field['label'], (string) ($field['value'] ?? '')),
                fn (Form $form): bool => $this->save($field, trim($form->value('value'))),
            ),
            'long_text' => $this->edit("{$field['label']} (markdown)", (string) ($field['value'] ?? ''), fn (string $text): bool => $this->save($field, $text)),
            'list' => $this->edit("{$field['label']} (one item per line)", implode("\n", (array) ($field['value'] ?? [])), fn (string $text): bool => $this->save(
                $field,
                array_values(array_filter(array_map(trim(...), explode("\n", $text)), fn (string $item): bool => $item !== '')),
            )),
            default => $this->editTable(new InfoTable($this->viewer, (string) $field['key'])),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  string|list<string>|null  $value  null empties the field
     */
    private function save(array $field, string|array|null $value): bool
    {
        try {
            $this->viewer->saveInfo([$field['key'] => $value]);
        } catch (ServiceError|RuntimeException $problem) {
            $this->viewer->message->set($problem->getMessage(), true);

            return false;
        }
        $this->viewer->message->set("Saved '{$field['label']}'.");

        return true;
    }

    public function handle(object $event): void
    {
        $request = $this->viewed();
        if ($request === null) {
            $this->viewing = null;
            parent::handle($event);

            return;
        }
        $this->activity();
        if ($event instanceof CharKeyEvent && strtolower($event->char) === 'a') {
            $this->viewing = null;
            $this->viewer->act('project_info.approve', ['id' => $request['id']], "Saved: {$request['summary']}.");
        } elseif ($event instanceof CharKeyEvent && strtolower($event->char) === 'r') {
            $this->viewing = null;
            $this->viewer->act('project_info.deny', ['id' => $request['id']], "Denied: {$request['summary']}.");
        } elseif ($event instanceof CodedKeyEvent) {
            match ($event->code) {
                KeyCode::Esc => $this->viewing = null,
                KeyCode::Up => $this->preview->scroll(-1),
                KeyCode::Down => $this->preview->scroll(1),
                KeyCode::PageUp => $this->preview->page(-1),
                KeyCode::PageDown => $this->preview->page(1),
                default => null,
            };
        } else {
            $this->preview->wheel($event);
        }
    }

    public function build(): Widget
    {
        $request = $this->viewed();
        if ($request === null) {
            return parent::build();
        }
        $text = $this->requestText($request);

        return $this->preview->widget(
            fn (int $total, int $height, int $scroll): string => "{$request['client']} (says so itself) asks"
                .($total > $height ? ' · '.min($total, $scroll + $height)."/{$total}" : ''),
            $request['id'],
            md5($text),
            fn (int $width): array => array_map(Line::fromString(...), $this->wrap($text, max(10, $width))),
        );
    }

    public function isEditing(): bool
    {
        return $this->viewed() !== null || parent::isEditing();
    }

    public function hint(): string
    {
        return $this->viewed() !== null ? 'a approve · r deny · ↑↓ PgUp PgDn scroll · Esc close' : parent::hint();
    }

    /**
     * @return array{id: string, client: string, summary: string, changes: list<array<string, mixed>>}|null
     */
    private function viewed(): ?array
    {
        if ($this->viewing === null) {
            return null;
        }
        foreach ($this->viewer->infoRequests as $request) {
            if ($request['id'] === $this->viewing) {
                return $request;
            }
        }

        return null;
    }

    /**
     * Every changed field with its value before and after, in full.
     *
     * @param  array{id: string, client: string, summary: string, changes: list<array<string, mixed>>}  $request
     */
    private function requestText(array $request): string
    {
        $parts = [];
        foreach ($request['changes'] as $change) {
            $type = (string) ($change['type'] ?? 'text');
            $parts[] = (string) $change['label']."\n\nNow:\n".$this->valueText($type, $change['before'] ?? '')."\n\nWould become:\n".$this->valueText($type, $change['after'] ?? '');
        }

        return implode("\n\n────────\n\n", $parts);
    }

    private function valueText(string $type, mixed $value): string
    {
        $text = match (true) {
            $type === 'table' && is_array($value) => $this->table($value),
            is_array($value) => implode("\n", array_map(fn (mixed $item): string => '- '.(is_string($item) ? $item : (string) json_encode($item)), $value)),
            default => (string) $value,
        };

        return $text === '' ? '(empty)' : $text;
    }

    /**
     * Wraps text to the pane by display width, on grapheme boundaries (never inside a character, also in a long word
     * or text without spaces), so the text the user approves is shown as it is.
     *
     * @return list<string>
     */
    private function wrap(string $text, int $width): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            array_push($lines, ...$this->wrapLine($line, $width));
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function wrapLine(string $line, int $width): array
    {
        if ($line === '') {
            return [''];
        }
        $lines = [];
        $current = '';
        foreach (preg_split('/(\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strwidth($current.$word) <= $width) {
                $current .= $word;

                continue;
            }
            if (trim($current) !== '') {
                $lines[] = rtrim($current);
            }
            $current = '';
            if (trim($word) === '') {
                continue;
            }
            // A word wider than the pane is cut between graphemes.
            preg_match_all('/\X/u', $word, $graphemes);
            foreach ($graphemes[0] as $grapheme) {
                if ($current !== '' && mb_strwidth($current.$grapheme) > $width) {
                    $lines[] = $current;
                    $current = '';
                }
                $current .= $grapheme;
            }
        }
        if ($current !== '' || $lines === []) {
            $lines[] = rtrim($current);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $table
     */
    private function table(array $table): string
    {
        $columns = $table['columns'] ?? [];
        $lines = [implode(' | ', $columns)];
        foreach ($table['rows'] ?? [] as $row) {
            $lines[] = implode(' | ', array_map(fn (string $column): string => (string) ($row[$column] ?? ''), $columns));
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function field(): array
    {
        return $this->viewer->info['fields'][$this->selected] ?? [];
    }
}
