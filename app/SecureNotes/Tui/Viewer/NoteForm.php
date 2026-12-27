<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Note;
use App\SecureNotes\Data\Table;
use App\SecureNotes\Notes\NoteService;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Tui\InputPane;
use TheVosCache\McpSuite\Tui\TextInput;
use TheVosCache\McpSuite\Tui\Theme;

/**
 * The form for a note: title, folder and summary, plus the body for a markdown note or the columns for a new table.
 * Editing a table's title, folder and summary uses it without the last field. It only collects input; the tab saves.
 */
final class NoteForm
{
    public const string SUBMIT = 'submit';

    public const string CANCEL = 'cancel';

    private readonly TextInput $title;

    private readonly TextInput $folder;

    private readonly TextInput $summary;

    private readonly TextInput $body;

    private readonly TextInput $columns;

    private int $field = 0;

    /**
     * @param  string  $format  Note::MARKDOWN or Note::TABLE
     * @param  array<string, mixed>|null  $note  the note being edited, as notes.get gives it; null for a new one
     * @param  string  $place  where the note is or goes, such as "Space Team"
     */
    public function __construct(
        public readonly string $format,
        public readonly ?array $note = null,
        ?string $folder = null,
        private readonly string $place = '',
    ) {
        $this->title = new TextInput((string) ($note['title'] ?? ''), maxLength: NoteService::MAX_TITLE);
        $this->folder = new TextInput((string) ($note['folder'] ?? $folder ?? ''), maxLength: NoteService::MAX_FOLDER);
        $this->summary = new TextInput((string) ($note['summary'] ?? ''), maxLength: Note::MAX_SUMMARY);
        $this->body = new TextInput((string) ($note['body'] ?? ''), multiline: true, maxLength: NoteService::MAX_BODY);
        $this->columns = new TextInput('', maxLength: Table::MAX_COLUMNS * (Table::MAX_COLUMN_NAME + 2));
        $this->title->moveToStart();
    }

    public function title(): string
    {
        return $this->title->value();
    }

    public function folder(): string
    {
        return $this->folder->value();
    }

    public function summary(): string
    {
        return $this->summary->value();
    }

    public function body(): string
    {
        return $this->body->value();
    }

    /**
     * @return list<string>
     */
    public function columns(): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $this->columns->value())), fn (string $column): bool => $column !== ''));
    }

    public function hint(): string
    {
        return $this->fields()[$this->field] === 'body'
            ? 'Tab next field. Ctrl+S saves. Esc cancels. Enter adds a line, PgUp/PgDn scroll the body.'
            : 'Tab or Enter next field. Ctrl+S saves. Esc cancels.';
    }

    /**
     * @return self::SUBMIT|self::CANCEL|null
     */
    public function handle(object $event): ?string
    {
        if ($event instanceof CharKeyEvent && $event->char === 's' && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            return self::SUBMIT;
        }

        $count = count($this->fields());
        $field = $this->fields()[$this->field];

        if ($event instanceof CodedKeyEvent) {
            if ($event->code === KeyCode::Esc) {
                return self::CANCEL;
            }

            if (in_array($event->code, [KeyCode::Tab, KeyCode::BackTab], true)) {
                $this->field = ($this->field + ($event->code === KeyCode::Tab ? 1 : -1) + $count) % $count;

                return null;
            }

            if ($event->code === KeyCode::Enter && $field !== 'body') {
                if ($this->field === $count - 1) {
                    return self::SUBMIT;
                }

                $this->field++;

                return null;
            }
        }

        $this->input($field)->handle($event);

        return null;
    }

    public function build(): Widget
    {
        $panes = [];
        $constraints = [];
        $kind = $this->format === Note::TABLE ? 'table' : 'note';
        $heading = ($this->note === null ? "New {$kind}" : "Edit {$kind}").($this->place === '' ? '' : " in {$this->place}");

        foreach ($this->fields() as $index => $field) {
            $focused = $this->field === $index;
            $marker = $focused ? ' *' : '';

            if ($field === 'body') {
                $constraints[] = Constraint::min(5);
                $panes[] = InputPane::multiline('Body (markdown)'.$marker, $this->body, $focused);

                continue;
            }

            $constraints[] = Constraint::length(3);
            $label = match ($field) {
                'title' => $heading.': title',
                'folder' => 'Folder (optional, like decisions/2026)',
                'summary' => 'Summary: one or two lines for the AI index',
                default => 'Columns, separated by commas (like Name, Type, Status)',
            };
            $panes[] = Theme::pane($label.$marker, Theme::text($this->input($field)->render($focused)));
        }

        if (! in_array('body', $this->fields(), true)) {
            $constraints[] = Constraint::min(1);
            $panes[] = Theme::text($this->format === Note::TABLE && $this->note === null ? 'Rows are added in the table editor afterwards (a), or by an AI with notes_rows_add.' : '', Theme::muted());
        }

        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(...$constraints)
            ->widgets(...$panes);
    }

    /**
     * @return list<string>
     */
    private function fields(): array
    {
        return match (true) {
            $this->format === Note::MARKDOWN => ['title', 'folder', 'summary', 'body'],
            $this->note === null => ['title', 'folder', 'summary', 'columns'],
            default => ['title', 'folder', 'summary'],
        };
    }

    private function input(string $field): TextInput
    {
        return match ($field) {
            'title' => $this->title,
            'folder' => $this->folder,
            'summary' => $this->summary,
            'body' => $this->body,
            default => $this->columns,
        };
    }
}
