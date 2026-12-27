<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Note;
use App\SecureNotes\Data\Table;
use Closure;
use InvalidArgumentException;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\StatusMessage;
use TheVosCache\McpSuite\Tui\TextInput;
use TheVosCache\McpSuite\Tui\Theme;
use TheVosCache\McpSuite\Tui\TickResult;
use Throwable;

/**
 * Edits a table in place: move a cursor over the cells, change a cell, add and delete rows, add, rename and remove
 * columns, and for a table note change its title, folder and summary. Every change is saved at once through its
 * TableSource, which never overwrites a change made elsewhere in the meantime: the table is read again instead.
 */
final class TableEditor
{
    public const string CLOSE = 'close';

    private const string MODE_BROWSE = 'browse';

    private const string MODE_CELL = 'cell';

    private const string MODE_ADD_COLUMN = 'add_column';

    private const string MODE_RENAME_COLUMN = 'rename_column';

    private const string MODE_DELETE_ROW = 'delete_row';

    private const string MODE_DELETE_COLUMN = 'delete_column';

    private const string MODE_META = 'meta';

    private const float CHECK_SECONDS = 1.0;

    private string $mode = self::MODE_BROWSE;

    private int $row = 0;

    private int $column = 0;

    private TextInput $input;

    private int $confirmation = 0;

    private ?NoteForm $form = null;

    private readonly TableView $view;

    private float $checkedAt = 0.0;

    /** Why the table can no longer be edited; null while it can. */
    private ?string $gone = null;

    public function __construct(
        private readonly TableSource $source,
        private readonly StatusMessage $status,
    ) {
        $this->input = new TextInput;
        $this->view = new TableView;
        $this->checkedAt = microtime(true);
    }

    public function source(): TableSource
    {
        return $this->source;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function cursor(): array
    {
        return [$this->row, $this->column];
    }

    public function hint(): string
    {
        return match ($this->mode) {
            self::MODE_CELL, self::MODE_ADD_COLUMN, self::MODE_RENAME_COLUMN => 'Enter saves. Esc cancels.',
            self::MODE_DELETE_ROW, self::MODE_DELETE_COLUMN => 'Left/Right chooses. Enter confirms. Esc cancels.',
            self::MODE_META => (string) $this->form?->hint(),
            default => 'Arrows move. Enter edits the cell. a adds a row, Delete removes it. '.($this->source->mayChangeColumns() ? 'c adds a column, r renames it, x removes it. ' : '').($this->source instanceof NoteTable ? 'e edits title, folder and summary. ' : '').'w wraps long cells or not. Esc goes back.',
        };
    }

    public function build(): Widget
    {
        if ($this->mode === self::MODE_META && $this->form !== null) {
            return $this->form->build();
        }

        $table = $this->source->table();
        $count = count($table->rows);
        $main = Theme::pane(
            $this->source->title().' ('.$count.' '.($count === 1 ? 'row' : 'rows').') · '.$table->columns[$this->column],
            $this->view->widget($table, [$this->row, $this->column]),
        );

        return match ($this->mode) {
            self::MODE_CELL => Theme::overlay($main, 'Edit '.$table->columns[$this->column].' (row '.($this->row + 1).')', $this->input->render(true)),
            self::MODE_ADD_COLUMN => Theme::overlay($main, 'New column', "Name of the new column (added at the end):\n".$this->input->render(true)),
            self::MODE_RENAME_COLUMN => Theme::overlay($main, "Rename column '{$table->columns[$this->column]}'", "New name:\n".$this->input->render(true)),
            self::MODE_DELETE_ROW => Theme::overlay($main, 'Delete row', 'Delete row '.($this->row + 1).' ('.$this->rowText($table->rows[$this->row]['cells']).")? This cannot be undone.\n\n".Theme::confirmButtons($this->confirmation, 'Delete')),
            self::MODE_DELETE_COLUMN => Theme::overlay($main, 'Remove column', "Remove column '{$table->columns[$this->column]}' and all its cells? This cannot be undone.\n\n".Theme::confirmButtons($this->confirmation, 'Remove')),
            default => $main,
        };
    }

    /**
     * @return self::CLOSE|null
     */
    public function handle(object $event): ?string
    {
        if ($this->mode === self::MODE_BROWSE) {
            return $this->handleBrowse($event);
        }
        match ($this->mode) {
            self::MODE_META => $this->handleMeta($event),
            self::MODE_DELETE_ROW, self::MODE_DELETE_COLUMN => $this->handleConfirm($event),
            default => $this->handleInput($event),
        };

        return null;
    }

    /**
     * Pick up a change an AI made, unless the user is in the middle of one.
     */
    public function tick(): TickResult
    {
        if ($this->mode !== self::MODE_BROWSE || microtime(true) - $this->checkedAt < self::CHECK_SECONDS) {
            return TickResult::Idle;
        }

        $this->checkedAt = microtime(true);
        $before = $this->source->table();
        try {
            if (! $this->source->refresh()) {
                return TickResult::Idle;
            }
        } catch (Throwable $problem) {
            $this->gone = $problem->getMessage();

            return TickResult::Redraw;
        }

        $this->keepCursor($before);

        return TickResult::Redraw;
    }

    /**
     * Why the table went away while it was open (its note deleted, its field gone); the tab closes the editor then.
     */
    public function gone(): ?string
    {
        return $this->gone;
    }

    /**
     * @return self::CLOSE|null
     */
    private function handleBrowse(object $event): ?string
    {
        $table = $this->source->table();

        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) === 0) {
            match ($event->char) {
                'a' => $this->addRow(),
                'c', 'r', 'x' => $this->changeColumn($event->char, $table->columns[$this->column]),
                'd' => $table->rows === [] ? null : $this->confirm(self::MODE_DELETE_ROW),
                'e' => $this->source instanceof NoteTable ? $this->openMeta($this->source) : null,
                'w' => $this->view->wrap = ! $this->view->wrap,
                default => null,
            };

            return null;
        }

        if (! $event instanceof CodedKeyEvent) {
            return null;
        }

        $lastRow = max(0, count($table->rows) - 1);
        $lastColumn = count($table->columns) - 1;

        match ($event->code) {
            KeyCode::Esc => null,
            KeyCode::Up => $this->row = max(0, $this->row - 1),
            KeyCode::Down => $this->row = min($lastRow, $this->row + 1),
            KeyCode::Left => $this->column = max(0, $this->column - 1),
            KeyCode::Right => $this->column = min($lastColumn, $this->column + 1),
            KeyCode::Home => $this->column = 0,
            KeyCode::End => $this->column = $lastColumn,
            KeyCode::PageUp => $this->row = max(0, $this->row - 10),
            KeyCode::PageDown => $this->row = min($lastRow, $this->row + 10),
            KeyCode::Enter => $table->rows === [] ? $this->status->set('No rows yet. Press a to add one.', true) : $this->ask(self::MODE_CELL, $table->rows[$this->row]['cells'][$this->column]),
            KeyCode::Delete => $table->rows === [] ? null : $this->confirm(self::MODE_DELETE_ROW),
            default => null,
        };

        return $event->code === KeyCode::Esc ? self::CLOSE : null;
    }

    private function handleInput(object $event): void
    {
        if ($event instanceof CodedKeyEvent && $event->code === KeyCode::Esc) {
            $this->mode = self::MODE_BROWSE;

            return;
        }

        if (! ($event instanceof CodedKeyEvent && $event->code === KeyCode::Enter)) {
            $this->input->handle($event);

            return;
        }

        $value = $this->input->value();
        $mode = $this->mode;
        $this->mode = self::MODE_BROWSE;
        $table = $this->source->table();

        match ($mode) {
            self::MODE_CELL => $this->save(fn () => $this->source->setCell($table->rows[$this->row]['id'], $table->columns[$this->column], $value)),
            self::MODE_ADD_COLUMN => $this->save(function () use ($value): void {
                $this->source->addColumn($value);
                $this->column = count($this->source->table()->columns) - 1;
            }),
            default => $this->save(fn () => $this->source->renameColumn($table->columns[$this->column], $value)),
        };
    }

    private function handleConfirm(object $event): void
    {
        if (! $event instanceof CodedKeyEvent) {
            return;
        }

        if (in_array($event->code, [KeyCode::Left, KeyCode::Right, KeyCode::Tab, KeyCode::BackTab], true)) {
            $this->confirmation = 1 - $this->confirmation;

            return;
        }

        if (! in_array($event->code, [KeyCode::Enter, KeyCode::Esc], true)) {
            return;
        }

        $mode = $this->mode;
        $this->mode = self::MODE_BROWSE;
        if ($event->code === KeyCode::Esc || $this->confirmation !== 1) {
            return;
        }

        $table = $this->source->table();
        $mode === self::MODE_DELETE_ROW
            ? $this->save(fn () => $this->source->deleteRow($table->rows[$this->row]['id']))
            : $this->save(fn () => $this->source->removeColumn($table->columns[$this->column]));
    }

    private function handleMeta(object $event): void
    {
        $form = $this->form;
        if (! $form instanceof NoteForm) {
            return;
        }
        $result = $form->handle($event);
        if ($result === NoteForm::CANCEL) {
            $this->form = null;
            $this->mode = self::MODE_BROWSE;
        } elseif ($result === NoteForm::SUBMIT && $this->source instanceof NoteTable) {
            $source = $this->source;
            if ($this->save(fn () => $source->changeMeta($form->title(), $form->folder(), $form->summary(), (string) ($form->note['updated_at'] ?? '')), keepMode: true)) {
                $this->form = null;
                $this->mode = self::MODE_BROWSE;
            }
        }
    }

    private function ask(string $mode, string $value): void
    {
        $this->input = new TextInput($value);
        $this->mode = $mode;
    }

    private function confirm(string $mode): void
    {
        $this->confirmation = 0;
        $this->mode = $mode;
    }

    private function openMeta(NoteTable $source): void
    {
        $this->form = new NoteForm(Note::TABLE, $source->note());
        $this->mode = self::MODE_META;
    }

    /**
     * A column's name is asked, or its removal confirmed; a table whose columns are fixed says why not.
     */
    private function changeColumn(string $key, string $column): void
    {
        if (! $this->source->mayChangeColumns()) {
            $this->status->set("The columns come from the project's template: change them on the dashboard's Templates tab.", true);

            return;
        }
        match ($key) {
            'c' => $this->ask(self::MODE_ADD_COLUMN, ''),
            'r' => $this->ask(self::MODE_RENAME_COLUMN, $column),
            default => $this->confirm(self::MODE_DELETE_COLUMN),
        };
    }

    /**
     * A new empty row below the cursor (or the first one), filled from its first cell.
     */
    private function addRow(): void
    {
        $rows = $this->source->table()->rows;
        $empty = $rows === [];
        if ($this->save(fn () => $this->source->addRow($empty ? null : $rows[$this->row]['id']))) {
            $this->row = $empty ? 0 : $this->row + 1;
            $this->column = 0;
        }
    }

    /**
     * Run one change. A conflict has read the table again; say so.
     *
     * @param  Closure(): void  $change
     */
    private function save(Closure $change, bool $keepMode = false): bool
    {
        $before = $this->source->table();
        try {
            $change();
            // The user's own change: the cursor stays where it is, also when its row says something else now.
            $this->keepCursorInside();

            return true;
        } catch (ServiceError $error) {
            $this->keepCursor($before);
            $this->status->set(match (true) {
                $error->errorCode !== 'conflict' => $error->getMessage(),
                $keepMode => 'This table was changed elsewhere (an AI?) after you opened this form. Copy what you need, press Esc and edit it again.',
                default => 'This table was changed elsewhere (an AI?) and has been read again. Make your change once more.',
            }, true);
        } catch (InvalidArgumentException $exception) {
            $this->status->set($exception->getMessage(), true);
        } catch (Throwable $exception) {
            $this->status->set('Could not save: '.$exception->getMessage(), true);
        }

        if (! $keepMode) {
            $this->mode = self::MODE_BROWSE;
        }

        return false;
    }

    /**
     * Keeps the cursor on its row and column after someone else changed the table, wherever they are now; when they are gone, on
     * what took their place.
     */
    private function keepCursor(Table $before): void
    {
        $table = $this->source->table();
        $row = $before->rows[$this->row] ?? null;
        $column = array_search($before->columns[$this->column] ?? null, $table->columns, true);
        if ($row !== null) {
            $now = $this->source->findRow($row);
            $this->row = $now ?? $this->row;
        }
        $this->column = $column === false ? $this->column : $column;
        $this->keepCursorInside();
    }

    private function keepCursorInside(): void
    {
        $table = $this->source->table();
        $this->row = max(0, min($this->row, count($table->rows) - 1));
        $this->column = max(0, min($this->column, count($table->columns) - 1));
    }

    /**
     * What a row says, short, to know it by.
     *
     * @param  list<string>  $cells
     */
    private function rowText(array $cells): string
    {
        $text = implode(' · ', array_filter(array_map(trim(...), $cells), fn (string $cell): bool => $cell !== ''));

        return $text === '' ? 'empty' : mb_strimwidth($text, 0, 60, '…');
    }
}
