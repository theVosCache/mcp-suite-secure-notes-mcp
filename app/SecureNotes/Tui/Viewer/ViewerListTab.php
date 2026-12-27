<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Viewer;

use App\SecureNotes\Data\Note;
use App\SecureNotes\Tui\ListTab;
use Closure;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Tui\MarkdownRenderer;
use TheVosCache\McpSuite\Tui\ScrollablePreview;
use TheVosCache\McpSuite\Tui\TickResult;

/**
 * A list tab of a container TUI. On top of what ListTab gives: a full-pane text editor, the form of a note, the table
 * editor, and a chosen item that scrolls (PgUp, PgDn and the mouse wheel).
 */
abstract class ViewerListTab extends ListTab
{
    private ?BodyEditor $editor = null;

    private ?TableEditor $tableEditor = null;

    private ?NoteForm $noteForm = null;

    /** The linked space the form's note is in, or goes to. */
    private ?string $noteSpace = null;

    private ?ScrollablePreview $scrolled = null;

    public function __construct(protected readonly ViewerData $viewer)
    {
        parent::__construct($viewer);
    }

    /**
     * Makes the chosen item's lines for a pane of this width: detail() as plain text, unless a tab styles its own.
     *
     * @return Closure(int): list<Line>
     */
    protected function detailLines(): Closure
    {
        $detail = $this->detail();

        return fn (int $width): array => (new MarkdownRenderer)->plain($detail, $width);
    }

    /** What the detail is about: it scrolls back to the top when this changes. */
    protected function detailKey(): string
    {
        return (string) $this->selected;
    }

    /** How much of the width the list takes, in percent. */
    protected function listWidth(): int
    {
        return 45;
    }

    /**
     * @param  Closure(string): bool  $onSave  true when the editor may close
     */
    protected function edit(string $title, string $text, Closure $onSave): void
    {
        $this->editor = new BodyEditor($title, $text, $onSave);
    }

    protected function editTable(TableSource $source): void
    {
        $this->tableEditor = new TableEditor($source, $this->viewer->message);
    }

    /**
     * Opens a note to edit, as it is stored now: a table in the table editor, other notes in the form. A space with a
     * read link can only be read.
     */
    protected function editNote(string $id, ?string $space): void
    {
        if (! $this->mayWrite($space)) {
            return;
        }
        try {
            $note = $this->viewer->backend->call('notes.get', ['id' => $id, ...($space === null ? [] : ['space' => $space])])['note'];
        } catch (ServiceError|RuntimeException $problem) {
            $this->viewer->message->set($problem->getMessage(), true);

            return;
        }
        if (isset($note['table'])) {
            $this->editTable(new NoteTable($this->viewer, $note, $space));

            return;
        }
        $this->noteForm = new NoteForm(Note::MARKDOWN, $note, place: $this->place($space));
        $this->noteSpace = $space;
    }

    /**
     * Whether this viewer may change notes there; says so when not. (The service checks it as well.)
     */
    protected function mayWrite(?string $space): bool
    {
        $linked = $space === null ? null : $this->viewer->space($space);
        if ($linked !== null && $linked['locked']) {
            $this->viewer->message->set("The space '{$linked['name']}' is locked: unlock it in the Spaces tab first.", true);

            return false;
        }
        if ($linked === null || $linked['mode'] === 'write') {
            return true;
        }
        $this->viewer->message->set("This project may only read '{$linked['name']}'. Give it a write link in Settings, or open the space itself with `securenotes space {$linked['slug']}`.", true);

        return false;
    }

    /**
     * The form for a new note or table, in the container itself or in a linked space.
     */
    protected function newNote(string $format, ?string $folder, ?string $space): void
    {
        if ($this->mayWrite($space)) {
            $this->noteForm = new NoteForm($format, folder: $folder, place: $this->place($space));
            $this->noteSpace = $space;
        }
    }

    /**
     * The form saved this note (a tab may select it).
     *
     * @param  array<string, mixed>  $note
     */
    protected function noteSaved(array $note, ?string $space): void {}

    /** Where a note is or goes, as the form's heading names it. */
    private function place(?string $space): string
    {
        return $space === null ? $this->viewer->title() : 'Space '.($this->viewer->space($space)['name'] ?? $space);
    }

    /** What the status line says after the form saved this note. */
    protected function savedMessage(string $title): string
    {
        return "Saved '{$title}'.";
    }

    public function handle(object $event): void
    {
        if ($this->editor instanceof BodyEditor) {
            $this->activity();
            $result = $this->editor->handle($event);
            if ($result === BodyEditor::CANCEL || ($result === BodyEditor::SAVE && ($this->editor->onSave)($this->editor->value()))) {
                $this->editor = null;
            }

            return;
        }
        if ($this->tableEditor instanceof TableEditor) {
            $this->activity();
            if ($this->tableEditor->handle($event) === TableEditor::CLOSE) {
                $this->tableEditor = null;
            }

            return;
        }
        if ($this->noteForm instanceof NoteForm) {
            $this->activity();
            $result = $this->noteForm->handle($event);
            if ($result === NoteForm::CANCEL) {
                $this->noteForm = null;
            } elseif ($result === NoteForm::SUBMIT) {
                $this->saveNote($this->noteForm);
            }

            return;
        }
        if (! $this->isEditing() && $this->scroll($event)) {
            $this->activity();

            return;
        }
        parent::handle($event);
    }

    public function build(): Widget
    {
        return $this->editor?->build() ?? $this->tableEditor?->build() ?? $this->noteForm?->build() ?? parent::build();
    }

    public function isEditing(): bool
    {
        return $this->editor instanceof BodyEditor || $this->tableEditor instanceof TableEditor || $this->noteForm instanceof NoteForm || parent::isEditing();
    }

    public function hint(): string
    {
        return $this->editor?->hint() ?? $this->tableEditor?->hint() ?? $this->noteForm?->hint() ?? parent::hint();
    }

    public function tick(): TickResult
    {
        $result = parent::tick();
        if ($this->tableEditor?->tick() !== TickResult::Redraw) {
            return $result;
        }
        if ($this->tableEditor->gone() !== null) {
            $this->viewer->message->set('The table was closed: '.$this->tableEditor->gone(), true);
            $this->tableEditor = null;
        }

        return TickResult::Redraw;
    }

    protected function arrange(Widget $list, Widget $detail): Widget
    {
        return GridWidget::default()
            ->direction(Direction::Horizontal)
            ->constraints(Constraint::percentage($this->listWidth()), Constraint::percentage(100 - $this->listWidth()))
            ->widgets($list, $detail);
    }

    protected function detailPane(bool $empty): Widget
    {
        if ($empty) {
            return parent::detailPane(true);
        }

        return $this->preview()->widget(
            function (int $total, int $height, int $scroll): string {
                $position = ScrollablePreview::position($total, $height, $scroll);

                return $this->detailTitle().($position === '' ? '' : ' · '.$position);
            },
            $this->detailKey(),
            $this->detailKey().'|'.$this->viewer->version,
            $this->detailLines(),
        );
    }

    /**
     * The form stays open, with what was typed, when saving fails.
     */
    private function saveNote(NoteForm $form): void
    {
        $space = $this->noteSpace;
        $new = $form->note === null;
        $fields = [
            'title' => trim($form->title()),
            'folder' => trim($form->folder()),
            'summary' => trim($form->summary()),
            ...($form->format === Note::TABLE ? ['columns' => $form->columns()] : ['body' => $form->body()]),
            ...($space === null ? [] : ['space' => $space]),
        ];
        try {
            $note = $this->viewer->backend->call($new ? 'notes.create' : 'notes.update', $new
                ? [...$fields, 'format' => $form->format]
                : [...$fields, 'id' => $form->note['id'], 'expected_updated_at' => $form->note['updated_at']])['note'];
        } catch (ServiceError|RuntimeException $problem) {
            $this->viewer->message->set($problem instanceof ServiceError && $problem->errorCode === 'conflict'
                ? 'This note was changed elsewhere (an AI?) after you opened it. Copy what you need, press Esc and edit it again.'
                : $problem->getMessage(), true);

            return;
        }
        $this->noteForm = null;
        $this->viewer->message->set($this->savedMessage((string) $note['title']));
        $this->viewer->reload();
        $this->viewer->tick();
        $this->noteSaved($note, $space);
        // A new table is empty: go straight to its editor to fill it.
        if ($new && isset($note['table'])) {
            $this->editTable(new NoteTable($this->viewer, $note, $space));
        }
    }

    private function scroll(object $event): bool
    {
        if ($this->preview()->wheel($event)) {
            return true;
        }
        if (! $event instanceof CodedKeyEvent || ! in_array($event->code, [KeyCode::PageUp, KeyCode::PageDown], true)) {
            return false;
        }
        $this->preview()->page($event->code === KeyCode::PageUp ? -1 : 1);

        return true;
    }

    protected function preview(): ScrollablePreview
    {
        return $this->scrolled ??= new ScrollablePreview;
    }
}
