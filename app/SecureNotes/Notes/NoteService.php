<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Data\Note;
use App\SecureNotes\Data\NoteReview;
use App\SecureNotes\Data\Table;
use App\SecureNotes\Exceptions\NoteConflict;
use App\SecureNotes\Support\Excerpt;
use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * Notes of one project or space, stored as vault items. Reads the session's vault on every call,
 * so it keeps working after the vault is swapped by a password change.
 *
 * Who writes decides the review (NoteWriter): the user's changes are reviewed at once, an AI's straight on a space
 * leave the review as it was, and an AI's through a project leave the note unreviewed, keeping the last reviewed
 * version; such an AI's delete only asks for it. Everything an AI writes passes NoteChecks first.
 */
final readonly class NoteService
{
    public const int MAX_TITLE = 120;

    public const int MAX_FOLDER = 255;

    public const int MAX_BODY = 200_000;

    private NoteWriter $writer;

    public function __construct(private ContainerSession $session, ?NoteWriter $writer = null)
    {
        $this->writer = $writer ?? NoteWriter::user();
    }

    /**
     * @return list<Note> ordered by folder (notes without folder first), then title
     */
    public function all(): array
    {
        $notes = [];
        foreach ($this->session->vault()->ids() as $id) {
            $note = $this->get($id);
            if ($note !== null) {
                $notes[] = $note;
            }
        }

        usort($notes, fn (Note $a, Note $b): int => [strtolower((string) $a->folder), strtolower($a->title)] <=> [strtolower((string) $b->folder), strtolower($b->title)]);

        return $notes;
    }

    public function get(string $id): ?Note
    {
        if (! ItemId::isValid($id)) {
            return null;
        }

        $content = $this->session->vault()->read($id);
        if ($content === null) {
            return null;
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && ($data['type'] ?? null) === Note::TYPE ? Note::fromArray($id, $data) : null;
    }

    /**
     * A markdown note. Title, body and summary are all required: the summary is the line other AIs read in the index.
     */
    public function create(string $title, string $body, ?string $folder, string $summary): Note
    {
        $now = $this->timestamp();

        return $this->save(null, new Note(ItemId::generate(), $this->validTitle($title), $this->normalizeFolder($folder), $this->validBody($body), $now, $now, $this->validSummary($summary)));
    }

    /**
     * Only the given fields change. Pass the folder as an empty string to move a note out of its folder; an empty body
     * or summary is refused, since both are required. A table note has no body: its cells change through the table
     * methods below. With $expectedUpdatedAt the change is refused when the note was updated after that moment.
     */
    public function update(string $id, ?string $title = null, ?string $body = null, ?string $folder = null, ?string $expectedUpdatedAt = null, ?string $summary = null): Note
    {
        $current = $this->current($id, $expectedUpdatedAt);

        throw_if($body !== null && $current->isTable(), InvalidArgumentException::class, 'This is a table note; it has no body. Change its rows and columns instead.');

        return $this->save($current, new Note(
            id: $current->id,
            title: $title === null ? $current->title : $this->validTitle($title),
            folder: $folder === null ? $current->folder : $this->normalizeFolder($folder),
            body: $body === null ? $current->body : $this->validBody($body),
            createdAt: $current->createdAt,
            updatedAt: $this->timestamp(),
            summary: $summary === null ? $current->summary : $this->validSummary($summary),
            table: $current->table,
        ));
    }

    /**
     * A table note: title, summary and at least one column are required; rows may come later.
     *
     * @param  list<string>  $columns
     * @param  list<array<string, string>>  $rows  cells by column name
     */
    public function createTable(string $title, ?string $folder, string $summary, array $columns, array $rows = []): Note
    {
        [$table] = Table::withColumns($columns)->withRows($rows);
        $now = $this->timestamp();

        return $this->save(null, new Note(ItemId::generate(), $this->validTitle($title), $this->normalizeFolder($folder), '', $now, $now, $this->validSummary($summary), $table));
    }

    /**
     * Add rows (cells by column name) after the row with id $after, or at the end.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{0: Note, 1: list<string>} the note and the ids of the new rows
     */
    public function addRows(string $id, array $rows, ?string $after = null, ?string $expectedUpdatedAt = null): array
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);
        throw_if($rows === [], InvalidArgumentException::class, 'Give at least one row.');

        [$table, $ids] = $current->tableOf()->withRows($rows, $after === null ? null : $current->tableOf()->rowIndex($after));

        return [$this->withTable($current, $table), $ids];
    }

    /**
     * @param  array<string, string>  $cells  by column name; the other cells stay
     */
    public function updateRow(string $id, string $rowId, array $cells, ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);

        return $this->withTable($current, $current->tableOf()->withRowUpdated($rowId, $cells));
    }

    /**
     * @param  list<string>  $rowIds
     */
    public function deleteRows(string $id, array $rowIds, ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);
        throw_if($rowIds === [], InvalidArgumentException::class, 'Give at least one row id.');

        return $this->withTable($current, $current->tableOf()->withoutRows($rowIds));
    }

    /**
     * Any change to a table note's table, in one write.
     *
     * @param  Closure(Table): Table  $change
     */
    public function changeTable(string $id, Closure $change, ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);

        return $this->withTable($current, $change($current->tableOf()));
    }

    public function addColumn(string $id, string $name, ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);

        return $this->withTable($current, $current->tableOf()->withColumnAdded($name));
    }

    public function renameColumn(string $id, string $from, string $to, ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);

        return $this->withTable($current, $current->tableOf()->withColumnRenamed($from, $to));
    }

    public function removeColumn(string $id, string $name, ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);

        return $this->withTable($current, $current->tableOf()->withoutColumn($name));
    }

    /**
     * Several column changes in one write: renames first, then removals, then additions.
     *
     * @param  list<string>  $add
     * @param  array<string, string>  $rename  old name => new name
     * @param  list<string>  $remove
     */
    public function changeColumns(string $id, array $add = [], array $rename = [], array $remove = [], ?string $expectedUpdatedAt = null): Note
    {
        $current = $this->currentTable($id, $expectedUpdatedAt);
        $table = $current->tableOf();

        foreach ($rename as $from => $to) {
            $table = $table->withColumnRenamed((string) $from, $to);
        }

        foreach ($remove as $name) {
            $table = $table->withoutColumn($name);
        }

        foreach ($add as $name) {
            $table = $table->withColumnAdded($name);
        }

        return $this->withTable($current, $table);
    }

    /**
     * @return bool true when it is gone; false when an AI working through a project only asked for it (the note
     *              stays, marked, until the user approves or rejects the deletion)
     */
    public function delete(string $id, ?string $expectedUpdatedAt = null): bool
    {
        $current = $this->current($id, $expectedUpdatedAt);

        // A note an AI created and nobody reviewed yet may go at once; a reviewed one waits for the user.
        if ($this->writer->needsReview() && $current->review?->status !== NoteReview::NEW) {
            $this->store($current->withReview(new NoteReview(NoteReview::DELETE, $this->writer->client, $this->timestamp(), $current->review->previous ?? $current->snapshot())));

            return false;
        }

        $this->session->vault()->delete($id);

        return true;
    }

    /**
     * @return list<Note> the notes waiting for the user's review
     */
    public function unreviewed(): array
    {
        return array_values(array_filter($this->all(), fn (Note $note): bool => ! $note->isReviewed()));
    }

    /**
     * The user accepts what an AI did: the note is reviewed, or (a requested deletion) deleted.
     */
    public function approve(string $id): void
    {
        $current = $this->get($id) ?? throw new InvalidArgumentException('Note not found.');
        if ($current->review?->status === NoteReview::DELETE) {
            $this->session->vault()->delete($id);

            return;
        }

        $this->store($current->withReview(null));
    }

    /**
     * The user undoes what an AI did: a new note goes, a changed one gets its last reviewed version back, and a
     * requested deletion is called off (with the last reviewed version as well).
     */
    public function revert(string $id): void
    {
        $current = $this->get($id) ?? throw new InvalidArgumentException('Note not found.');
        if ($current->review === null) {
            return;
        }

        if ($current->review->previous === null) {
            $this->session->vault()->delete($id);

            return;
        }

        $restored = Note::fromArray($id, $current->review->previous);
        $this->store(new Note($id, $restored->title, $restored->folder, $restored->body, $restored->createdAt, $this->timestamp(), $restored->summary, $restored->table, null, $restored->aiWriter));
    }

    /**
     * The note as it is now, refused when it changed after $expectedUpdatedAt (whoever read the note passes its update
     * time back, so a change made in between is not overwritten).
     */
    private function current(string $id, ?string $expectedUpdatedAt): Note
    {
        $current = $this->get($id) ?? throw new InvalidArgumentException('Note not found.');

        if ($expectedUpdatedAt !== null && $expectedUpdatedAt !== $current->updatedAt) {
            throw NoteConflict::make();
        }

        return $current;
    }

    private function currentTable(string $id, ?string $expectedUpdatedAt): Note
    {
        $current = $this->current($id, $expectedUpdatedAt);
        throw_unless($current->isTable(), InvalidArgumentException::class, 'This is a markdown note, not a table. Change its body with notes_update.');

        return $current;
    }

    private function withTable(Note $current, Table $table): Note
    {
        return $this->save($current, new Note($current->id, $current->title, $current->folder, '', $current->createdAt, $this->timestamp(), $current->summary, $table));
    }

    /**
     * Store a new or changed note with the review its writer gives it.
     *
     * @param  Note|null  $before  the note as it was; null for a new one
     */
    private function save(?Note $before, Note $note): Note
    {
        if (! $this->writer->isUser()) {
            (new NoteChecks)->check($note, $this->all());
        }

        $note = $note->withReview(match (true) {
            $this->writer->isUser() => null,
            ! $this->writer->needsReview() => $before?->review,
            $before === null => new NoteReview(NoteReview::NEW, $this->writer->client, $note->updatedAt),
            $before->review === null => new NoteReview(NoteReview::CHANGED, $this->writer->client, $note->updatedAt, $before->snapshot()),
            // Changed again before the user looked: still new, or changed since the same reviewed version.
            default => new NoteReview($before->review->status === NoteReview::NEW ? NoteReview::NEW : NoteReview::CHANGED, $this->writer->client, $note->updatedAt, $before->review->previous),
        });

        // Who wrote the text, for a later reader: an AI straight on a space is named (there is no review), the user's
        // own change makes it theirs, and through a project the review names the AI.
        $note = $note->withAiWriter(match (true) {
            $this->writer->isUser() => null,
            ! $this->writer->needsReview() => $this->writer->client,
            default => $before?->aiWriter,
        });

        $this->store($note);

        return $note;
    }

    /**
     * With microseconds: the update check compares these, and two edits in one second must differ.
     */
    private function timestamp(): string
    {
        return now()->format('Y-m-d\TH:i:s.uP');
    }

    public function normalizeFolder(?string $folder): ?string
    {
        if ($folder === null) {
            return null;
        }

        $folder = trim((string) preg_replace('#/+#', '/', str_replace('\\', '/', trim($folder))), '/');
        throw_if(mb_strlen($folder) > self::MAX_FOLDER, InvalidArgumentException::class, 'Folder must not exceed '.self::MAX_FOLDER.' characters.');

        return $folder === '' ? null : $folder;
    }

    private function validSummary(string $summary): string
    {
        $summary = Excerpt::cleanSummary($summary);
        throw_if($summary === null, InvalidArgumentException::class, 'Note summary is required: one or two lines saying what the note holds, for the notes index.');

        throw_if(mb_strlen($summary) > Note::MAX_SUMMARY, InvalidArgumentException::class, 'Summary must not exceed '.Note::MAX_SUMMARY.' characters.');

        return $summary;
    }

    private function validTitle(string $title): string
    {
        $title = trim($title);
        throw_if($title === '', InvalidArgumentException::class, 'Note title is required.');

        throw_if(mb_strlen($title) > self::MAX_TITLE, InvalidArgumentException::class, 'Note title must not exceed '.self::MAX_TITLE.' characters.');

        return $title;
    }

    private function validBody(string $body): string
    {
        throw_if(trim($body) === '', InvalidArgumentException::class, 'Note body is required: the markdown text of the note.');

        throw_if(mb_strlen($body) > self::MAX_BODY, InvalidArgumentException::class, 'Note body must not exceed '.self::MAX_BODY.' characters.');

        return $body;
    }

    private function store(Note $note): void
    {
        $this->session->vault()->write($note->id, json_encode($note->toStored(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
