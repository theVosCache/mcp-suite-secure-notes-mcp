<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Note;
use App\SecureNotes\Data\NoteReview;
use App\SecureNotes\Data\Table;
use App\SecureNotes\Notes\NoteTree;
use App\SecureNotes\Notes\TreeRow;
use Closure;
use Illuminate\Support\Facades\Date;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\Event\MouseEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;
use PhpTui\Term\MouseEventKind;
use PhpTui\Tui\Extension\Core\Widget\Buffer\BufferContext;
use PhpTui\Tui\Extension\Core\Widget\BufferWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use TheVosCache\McpSuite\Common\Time\LocalTime;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\Theme;
use Throwable;

/**
 * The notes of the container as a folder tree with a preview (as mdvrc's); a project's linked spaces are branches of
 * their own. ▦ is a table, ◆ a note an AI wrote that waits for review. n writes a note, t makes a table, e or Enter
 * edits, d or Delete deletes. f hides the tree: the preview gets the full width and the arrows scroll it. A space with a
 * read link can only be read (the service checks it too).
 */
final class NotesTab extends ViewerListTab
{
    private readonly MarkdownRenderer $markdown;

    private readonly TableView $tableView;

    /** @var array<string, list<Note>> the notes by space ('' is the container itself), without their text */
    private array $notes = [];

    /** @var list<TreeRow> */
    private array $rows = [];

    /** @var array<string, true> folded folders by TreeRow::collapseKey(), and folded spaces by their row's key */
    private array $folded = [];

    private ?string $selectedKey = null;

    private int $loaded = -1;

    private bool $rendered = true;

    private bool $treeHidden = false;

    /** The table the preview's scroll position belongs to. */
    private ?string $tableShown = null;

    /** @var array{0: string, 1: array<string, mixed>}|null the note last fetched with its text, by row and update time */
    private ?array $fetched = null;

    /**
     * @param  string|null  $only  show only this linked space's notes (the Spaces tab)
     */
    public function __construct(ViewerData $viewer, private readonly ?string $only = null)
    {
        parent::__construct($viewer);
        $this->markdown = new MarkdownRenderer;
        $this->tableView = new TableView;
    }

    public function title(): string
    {
        return 'Notes';
    }

    public function handle(object $event): void
    {
        $this->load();
        if ($this->isEditing()) {
            parent::handle($event);

            return;
        }
        $this->activity();
        if ($this->selectedTable() instanceof Note && $this->scrollTable($event)) {
            return;
        }
        if ($event instanceof CodedKeyEvent && $this->handleCoded($event->code)) {
            return;
        }
        if ($event instanceof CharKeyEvent && ($event->modifiers & KeyModifiers::CONTROL) !== 0) {
            return;
        }
        parent::handle($event);
        $this->selectedKey = $this->rows[$this->selected]->key ?? null;
    }

    public function build(): Widget
    {
        $this->load();

        return $this->treeHidden && ! $this->isEditing() ? $this->detailPane($this->rows === []) : parent::build();
    }

    protected function listTitle(): string
    {
        return 'Notes ('.count($this->notes[(string) $this->only] ?? []).')';
    }

    protected function listWidth(): int
    {
        return 35;
    }

    protected function detailTitle(): string
    {
        return 'Preview'.($this->row()?->note === null ? '' : ($this->rendered ? ' · markdown' : ' · raw'));
    }

    protected function empty(): string
    {
        return '(no notes yet)';
    }

    protected function emptyDetail(): string
    {
        if ($this->only !== null) {
            return "No notes in this space yet.\n\nn writes one.";
        }

        return "No notes yet. n writes one.\n\nOr ask your AI to fill this {$this->viewer->kind} through MCP: it uses the notes_* tools of the securenotes server, with the code at the top right.";
    }

    protected function items(): array
    {
        return array_map(function (TreeRow $row): string {
            $indent = str_repeat('  ', $row->depth);
            $fold = $row->expanded ? '▾ ' : '▸ ';

            return $indent.match (true) {
                $row->isProject() => "  {$row->label} (no notes yet)",
                $row->isSpace() => $row->locked ? "🔒 Space {$row->label} ({$row->mode}, locked)" : "{$fold}Space {$row->label} ({$row->mode}, {$row->noteCount})",
                $row->isFolder() => "{$fold}{$row->label} ({$row->noteCount})",
                // The marks come first: a long title may push the rest out of a narrow tree.
                default => ($row->note?->review === null ? '' : '◆ ').($row->note?->isTable() ? '▦ ' : ($row->note?->review === null ? '  ' : '')).$row->label.($row->note?->review === null ? '' : ' · '.$row->note->review->label()),
            };
        }, $this->rows);
    }

    protected function detail(): string
    {
        $row = $this->row();
        if (! $row instanceof TreeRow) {
            return '';
        }
        if ($row->isProject()) {
            return "{$row->label} has no notes of its own yet.\n\nn writes the first one here, t makes a table.";
        }
        if ($row->isSpace()) {
            return "Space: {$row->label}\n".($row->locked
                ? "\nIt is locked. Unlock it in the Spaces tab to see its notes here."
                : "{$row->noteCount} ".($row->noteCount === 1 ? 'note' : 'notes').", {$row->mode} link\n\nEnter or Left/Right folds and unfolds it.");
        }

        return "Folder: {$row->folderPath}\n{$row->noteCount} ".($row->noteCount === 1 ? 'note' : 'notes').' in total'
            .($row->folderCount === 0 ? '' : ", {$row->folderCount} ".($row->folderCount === 1 ? 'subfolder' : 'subfolders'))
            ."\n\nEnter or Left/Right folds and unfolds it.";
    }

    protected function detailKey(): string
    {
        return $this->selectedKey.($this->rendered ? '|markdown' : '|raw');
    }

    protected function detailLines(): Closure
    {
        $row = $this->row();
        if (! $row?->note instanceof Note) {
            return parent::detailLines();
        }
        $body = (string) ($this->fetch($row)['body'] ?? '');

        return fn (int $width): array => [...$this->head($row->note, $width), Line::fromString(''), ...($this->rendered ? $this->markdown->render($body, $width) : $this->markdown->plain($body, $width))];
    }

    protected function detailPane(bool $empty): Widget
    {
        $row = $this->row();
        if ($empty || ! $row?->note instanceof Note || ! $row->note->isTable()) {
            return parent::detailPane($empty);
        }
        $table = Table::fromStored((array) ($this->fetch($row)['table'] ?? ['columns' => $row->note->tableOf()->columns]));
        if ($this->tableShown !== $this->selectedKey) {
            $this->tableShown = $this->selectedKey;
            $this->tableView->reset();
        }
        $count = count($table->rows);

        return Theme::pane('Preview · table · '.$count.' '.($count === 1 ? 'row' : 'rows').' · e or Enter edits', BufferWidget::new(function (BufferContext $context) use ($row, $table): void {
            // The head as high as its text needs at this width, but never more than half: the table must show too.
            $head = array_slice($this->head($row->note, max(1, $context->area->width)), 0, max(1, intdiv($context->area->height, 2)));
            $context->draw(GridWidget::default()
                ->direction(Direction::Vertical)
                ->constraints(Constraint::length(count($head) + 1), Constraint::min(0))
                ->widgets(ParagraphWidget::fromLines(...$head), $this->tableView->widget($table)));
        }));
    }

    protected function keys(): string
    {
        if ($this->treeHidden) {
            return 'Tree hidden: arrows, PgUp/PgDn, Home/End scroll. f shows the tree. e/Enter edits, d deletes, m raw.';
        }
        $table = $this->selectedTable() instanceof Note;

        return 'Up/Down select, Left/Right fold, f hides tree. n note, t table, e edits, d deletes, m raw. PgUp/PgDn'.($table ? ', [ ] scroll, w wrap.' : ' scroll.');
    }

    protected function key(string $char): void
    {
        $row = $this->row();
        $space = $row instanceof TreeRow ? $row->space ?? $this->only : $this->only;
        match ($char) {
            'm' => $this->rendered = ! $this->rendered,
            'f' => $this->treeHidden = ! $this->treeHidden,
            'w' => $this->tableView->wrap = ! $this->tableView->wrap,
            '[' => $this->tableView->scroll(columns: -1),
            ']' => $this->tableView->scroll(columns: 1),
            'n' => $this->newNote(Note::MARKDOWN, $row->folderPath ?? $row?->note?->folder, $space),
            't' => $this->newNote(Note::TABLE, $row->folderPath ?? $row?->note?->folder, $space),
            'e' => $row?->note instanceof Note ? $this->editNote($row->note->id, $space) : $this->viewer->message->set('Select a note to edit.', true),
            'd' => $this->delete($row, $space),
            default => null,
        };
    }

    protected function noteSaved(array $note, ?string $space): void
    {
        $path = [];
        foreach (explode('/', (string) ($note['folder'] ?? '')) as $folder) {
            $path[] = $folder;
            unset($this->folded[TreeRow::collapseKey(implode('/', $path), $this->rowSpace($space))]);
        }
        if ($space !== null) {
            unset($this->folded[TreeRow::spaceKey($space)]);
        }
        $this->selectedKey = TreeRow::noteKey((string) $note['id'], $this->rowSpace($space));
        $this->load();
    }

    private function delete(?TreeRow $row, ?string $space): void
    {
        if (! $row?->note instanceof Note) {
            $this->viewer->message->set('Select a note to delete.', true);

            return;
        }
        if (! $this->mayWrite($space)) {
            return;
        }
        $note = $row->note;
        $this->ask('Delete note', "Delete '{$note->title}'? This cannot be undone.", 'Delete', function () use ($note, $space): void {
            // Only as it was when the question came up: a change since then was not seen.
            $this->viewer->act('notes.delete', ['id' => $note->id, 'expected_updated_at' => $note->updatedAt, ...($space === null ? [] : ['space' => $space])], "Deleted '{$note->title}'.");
        });
    }

    /**
     * The keys that mean something else here than in a plain list. True when the key was used.
     */
    private function handleCoded(KeyCode $code): bool
    {
        if ($code === KeyCode::Enter || $code === KeyCode::Delete) {
            $row = $this->row();
            match (true) {
                $code === KeyCode::Delete => $this->key('d'),
                $row?->note instanceof Note => $this->key('e'),
                $row?->isProject() === true => $this->viewer->message->set('Press n to write the first note of this project.'),
                $row instanceof TreeRow => $this->fold($row, $row->expanded),
                default => null,
            };

            return true;
        }
        if ($this->treeHidden) {
            match ($code) {
                KeyCode::Up => $this->preview()->scroll(-1),
                KeyCode::Down => $this->preview()->scroll(1),
                KeyCode::Home => $this->preview()->top(),
                KeyCode::End => $this->preview()->bottom(),
                default => null,
            };

            return ! in_array($code, [KeyCode::PageUp, KeyCode::PageDown], true);
        }
        match ($code) {
            KeyCode::Home => $this->preview()->top(),
            KeyCode::End => $this->preview()->bottom(),
            KeyCode::Left => $this->foldOrLeave(),
            KeyCode::Right => $this->unfoldOrEnter(),
            default => null,
        };

        return in_array($code, [KeyCode::Home, KeyCode::End, KeyCode::Left, KeyCode::Right], true);
    }

    /**
     * Scrolls the table in the preview. True when the event was used.
     */
    private function scrollTable(object $event): bool
    {
        if ($event instanceof MouseEvent) {
            match ($event->kind) {
                MouseEventKind::ScrollUp => $this->tableView->scroll(rows: -3),
                MouseEventKind::ScrollDown => $this->tableView->scroll(rows: 3),
                default => null,
            };

            return true;
        }
        if (! $event instanceof CodedKeyEvent) {
            return false;
        }
        $arrows = [KeyCode::Up, KeyCode::Down, KeyCode::Left, KeyCode::Right];
        if (in_array($event->code, $arrows, true) && ! $this->treeHidden) {
            return false;
        }
        match ($event->code) {
            KeyCode::PageUp => $this->tableView->page(-1),
            KeyCode::PageDown => $this->tableView->page(1),
            KeyCode::Home => $this->tableView->top(),
            KeyCode::End => $this->tableView->bottom(),
            KeyCode::Up => $this->tableView->scroll(rows: -1),
            KeyCode::Down => $this->tableView->scroll(rows: 1),
            KeyCode::Left => $this->tableView->scroll(columns: -1),
            KeyCode::Right => $this->tableView->scroll(columns: 1),
            default => null,
        };

        return in_array($event->code, [...$arrows, KeyCode::PageUp, KeyCode::PageDown, KeyCode::Home, KeyCode::End], true);
    }

    private function unfoldOrEnter(): void
    {
        $row = $this->row();
        if (! $row instanceof TreeRow || $row->note instanceof Note || $row->isProject() || $row->locked) {
            return;
        }
        $row->expanded ? $this->select($this->selected + 1) : $this->fold($row, false);
    }

    private function foldOrLeave(): void
    {
        $row = $this->row();
        if (! $row instanceof TreeRow) {
            return;
        }
        if (! $row->note instanceof Note && $row->expanded) {
            $this->fold($row, true);

            return;
        }
        for ($index = $this->selected - 1; $index >= 0; $index--) {
            if ($this->rows[$index]->depth === $row->depth - 1) {
                $this->select($index);

                return;
            }
        }
    }

    private function fold(TreeRow $row, bool $fold): void
    {
        if ($row->locked) {
            $this->viewer->message->set("The space '{$row->label}' is locked: unlock it in the Spaces tab.", true);

            return;
        }
        $key = $row->isSpace() ? $row->key : TreeRow::collapseKey((string) $row->folderPath, $row->space);
        if ($fold) {
            $this->folded[$key] = true;
        } else {
            unset($this->folded[$key]);
        }
        $this->arrangeRows();
    }

    private function select(int $index): void
    {
        $this->selected = max(0, min(count($this->rows) - 1, $index));
        $this->selectedKey = $this->rows[$this->selected]->key ?? null;
    }

    private function row(): ?TreeRow
    {
        return $this->rows[$this->selected] ?? null;
    }

    private function selectedTable(): ?Note
    {
        $note = $this->row()?->note;

        return $note?->isTable() === true ? $note : null;
    }

    /** In the Spaces tab the space's notes are the tree itself, not a branch. */
    private function rowSpace(?string $space): ?string
    {
        return $this->only === null ? $space : null;
    }

    /**
     * Reads the notes again when the viewer loaded something new, keeping the selection on the same row.
     */
    private function load(): void
    {
        if ($this->loaded === $this->viewer->version) {
            return;
        }
        $this->loaded = $this->viewer->version;
        $this->notes = [(string) $this->only => $this->read($this->only)];
        if ($this->only === null) {
            foreach ($this->viewer->spaces() as $space) {
                $this->notes[$space['slug']] = $space['locked'] ? [] : $this->read((string) $space['slug']);
            }
        }
        $this->arrangeRows();
    }

    private function arrangeRows(): void
    {
        $tree = new NoteTree;
        $this->rows = $tree->rows($this->notes[(string) $this->only] ?? [], $this->folded);
        if ($this->rows === [] && $this->only === null && $this->viewer->spaces() !== []) {
            $this->rows[] = new TreeRow('project', 0, $this->viewer->title(), null, null);
        }
        foreach ($this->only === null ? $this->viewer->spaces() : [] as $space) {
            $slug = (string) $space['slug'];
            $key = TreeRow::spaceKey($slug);
            $notes = $this->notes[$slug] ?? [];
            $open = ! $space['locked'] && ! isset($this->folded[$key]);
            $this->rows[] = new TreeRow($key, 0, (string) $space['name'], null, null, $open, count($notes), space: $slug, locked: (bool) $space['locked'], mode: (string) $space['mode']);
            if ($open) {
                array_push($this->rows, ...$tree->rows($notes, $this->folded, $slug, 1));
            }
        }
        $index = array_search($this->selectedKey, array_map(fn (TreeRow $row): string => $row->key, $this->rows), true);
        $this->select($index === false ? $this->selected : $index);
    }

    /**
     * The notes of the container or a linked space without their text: titles and folders apart, which the index does
     * not give.
     *
     * @return list<Note>
     */
    private function read(?string $space): array
    {
        if ($this->viewer->isLocked() && $this->viewer->isEncrypted()) {
            return [];
        }
        try {
            $notes = $this->viewer->backend->call('notes.list', $space === null ? [] : ['space' => $space])['notes'];
        } catch (Throwable $problem) {
            $this->viewer->message->set('Could not read the notes: '.$problem->getMessage(), true);

            return [];
        }

        return array_values(array_map(fn (array $note): Note => new Note(
            (string) $note['id'],
            (string) $note['title'],
            $note['folder'],
            '',
            (string) $note['created_at'],
            (string) $note['updated_at'],
            $note['summary'],
            $note['format'] === Note::TABLE ? new Table($note['columns']) : null,
            isset($note['review']) ? new NoteReview($note['review']['status'], $note['review']['written_by'], $note['review']['at']) : null,
            $note['written_by_ai'] ?? null,
        ), $notes));
    }

    /**
     * The note with its text, read once per version of it.
     *
     * @return array<string, mixed>
     */
    private function fetch(TreeRow $row): array
    {
        $key = $row->key.'|'.$row->note?->updatedAt;
        if ($this->fetched === null || $this->fetched[0] !== $key) {
            $space = $row->space ?? $this->only;
            try {
                $this->fetched = [$key, $this->viewer->backend->call('notes.get', ['id' => (string) $row->note?->id, ...($space === null ? [] : ['space' => $space])])['note']];
            } catch (Throwable $problem) {
                $this->viewer->message->set($problem->getMessage(), true);

                return [];
            }
        }

        return $this->fetched[1];
    }

    /**
     * @return list<Line>
     */
    private function head(Note $note, int $width): array
    {
        $meta = ($note->folder === null ? '' : 'Folder: '.$note->folder."\n").'Updated: '.$this->moment($note->updatedAt)
            .($note->aiWriter === null ? '' : "\nWritten by {$note->aiWriter} (an AI, says so itself)");

        return [
            ...$this->markdown->plain($note->title, $width, Theme::accent()->addModifier(Modifier::BOLD)),
            ...($note->review === null ? [] : $this->markdown->plain($this->reviewLine($note->review), $width, Theme::danger())),
            ...$this->markdown->plain($meta, $width, Theme::muted()),
            ...($note->summary === null ? [] : $this->markdown->plain('Summary: '.$note->summary, $width, Theme::muted())),
        ];
    }

    private function reviewLine(NoteReview $review): string
    {
        return 'Unreviewed ('.$review->label().' by '.($review->by === '' ? 'an AI' : $review->by).', '.$this->moment($review->at).'). Approve or revert it in the project viewer\'s Review tab; editing it here approves it.';
    }

    private function moment(string $at): string
    {
        return $at === '' ? 'unknown' : LocalTime::format(Date::parse($at), 'Y-m-d H:i');
    }
}
