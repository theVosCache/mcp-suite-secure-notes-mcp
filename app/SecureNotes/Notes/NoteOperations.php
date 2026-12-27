<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Containers\ContainerSession;
use App\SecureNotes\Data\Note;
use App\SecureNotes\Exceptions\SessionLocked;
use InvalidArgumentException;

/**
 * The notes operations, run in the service against an unlocked container (ported from mdvrc's NoteTools, which ran in
 * a viewer). A call on a project works on the project's notes, or with `space` on a linked space: read always, write
 * only with a write link. Who writes decides the review (NoteWriter): the user's writes are reviewed at once, an AI's
 * through a project wait for the user's review.
 */
final class NoteOperations
{
    public const array READS = ['notes_index', 'notes_list', 'notes_get'];

    public const array WRITES = ['notes_create', 'notes_update', 'notes_delete', 'notes_rows_add', 'notes_row_update', 'notes_rows_delete'];

    public function changes(string $tool): bool
    {
        return in_array($tool, self::WRITES, true);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<LinkedSpace>  $spaces  a project's linked spaces, resolved by the service for this call
     * @param  bool  $byUser  the user (a TUI, the CLI) rather than an AI
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for bad input; the message is for the AI or the user
     */
    public function call(string $tool, array $arguments, ContainerSession $session, array $spaces, string $client, bool $byUser): array
    {
        if ($session->isLocked()) {
            throw SessionLocked::make();
        }

        // What an AI writes through a project waits for the user's review; straight on a space it does not.
        $writer = match (true) {
            $byUser => NoteWriter::user(),
            $session->config()->isSpace() => NoteWriter::ai($client),
            default => NoteWriter::aiThroughProject($client),
        };
        $base = $session;
        $session = $this->target($tool, $arguments, $session, $spaces);
        $notes = new NoteService($session, $writer);

        return match ($tool) {
            'notes_index' => $session === $base
                ? (new NoteIndex)->build($session, $this->optionalString($arguments, 'folder'), $spaces)
                : (new NoteIndex)->build($session, $this->optionalString($arguments, 'folder')),
            'notes_list' => ['notes' => $this->list($notes, $arguments)],
            'notes_get' => ['note' => $this->shown($notes->get($this->string($arguments, 'id')) ?? throw new InvalidArgumentException('Note not found.'), $byUser)],
            'notes_create' => ['note' => $this->shown($this->create($notes, $arguments), $byUser)],
            'notes_update' => ['note' => $this->shown($this->update($notes, $arguments), $byUser)],
            'notes_delete' => $this->delete($notes, $this->string($arguments, 'id')),
            'notes_rows_add' => $this->addRows($notes, $arguments, $byUser),
            'notes_row_update' => ['note' => $this->shown($notes->updateRow(
                $this->string($arguments, 'id'),
                $this->string($arguments, 'row_id'),
                $this->cells($arguments, 'cells'),
                $this->optionalString($arguments, 'expected_updated_at'),
            ), $byUser)],
            'notes_rows_delete' => ['note' => $this->shown($notes->deleteRows(
                $this->string($arguments, 'id'),
                $this->strings($arguments, 'row_ids'),
                $this->optionalString($arguments, 'expected_updated_at'),
            ), $byUser)],
            default => throw new InvalidArgumentException("Unknown tool {$tool}."),
        };
    }

    /**
     * A note with its text. An AI gets a table's rows by column name, the easiest shape to read; the user's screens get
     * the cells in the order of the columns, so a column called "id" is not taken for the row's id.
     *
     * @return array<string, mixed>
     */
    private function shown(Note $note, bool $byUser): array
    {
        $shown = $note->toArray();
        if ($byUser && $note->table !== null) {
            $shown['table'] = $note->table->toStored();
        }

        return $shown;
    }

    /**
     * The session a call works on: the container, or (for a project, with `space`) a linked space.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<LinkedSpace>  $spaces
     */
    private function target(string $tool, array $arguments, ContainerSession $session, array $spaces): ContainerSession
    {
        $name = $this->optionalString($arguments, 'space');
        if ($name === null || trim($name) === '' || $session->config()->isSpace()) {
            return $session;
        }

        $project = $session->config()->name;
        $space = null;
        foreach ($spaces as $linked) {
            if ($linked->slug === trim($name) || strcasecmp($linked->name, trim($name)) === 0) {
                $space = $linked;
            }
        }
        if ($space === null) {
            $names = array_map(fn (LinkedSpace $space): string => $space->name, $spaces);

            throw new InvalidArgumentException("Project '{$project}' is not linked to a space '{$name}'. ".($names === [] ? 'It has no linked spaces.' : 'Its linked spaces: '.implode(', ', $names).'.'));
        }

        if ($space->session === null || $space->isLocked()) {
            throw new InvalidArgumentException("The space '{$space->name}' is locked. Ask the user to unlock it in the project's TUI (its Spaces tab).");
        }

        if ($this->changes($tool) && ! $space->mode->allowsWrite()) {
            throw new InvalidArgumentException("Project '{$project}' may only read the space '{$space->name}'. Ask the user for a write link before writing there; do not write it elsewhere instead.");
        }

        return $space->session;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function create(NoteService $notes, array $arguments): Note
    {
        $format = $this->optionalString($arguments, 'format') ?? Note::MARKDOWN;

        return match ($format) {
            Note::MARKDOWN => $notes->create(
                $this->string($arguments, 'title'),
                $this->string($arguments, 'body'),
                $this->optionalString($arguments, 'folder'),
                $this->string($arguments, 'summary'),
            ),
            Note::TABLE => $notes->createTable(
                $this->string($arguments, 'title'),
                $this->optionalString($arguments, 'folder'),
                $this->string($arguments, 'summary'),
                $this->strings($arguments, 'columns'),
                $this->rows($arguments, 'rows', required: false),
            ),
            default => throw new InvalidArgumentException("Argument 'format' must be 'markdown' or 'table'."),
        };
    }

    /**
     * The note's own fields, and for a table its columns, in one call.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function update(NoteService $notes, array $arguments): Note
    {
        $id = $this->string($arguments, 'id');
        $expected = $this->optionalString($arguments, 'expected_updated_at');
        $add = $this->strings($arguments, 'add_columns', required: false);
        $rename = $this->cells($arguments, 'rename_columns', required: false);
        $remove = $this->strings($arguments, 'remove_columns', required: false);
        $fields = ['title', 'body', 'folder', 'summary'];

        if ($add !== [] || $rename !== [] || $remove !== []) {
            $note = $notes->changeColumns($id, $add, $rename, $remove, $expected);
            // The columns were the change that was checked; the fields below build on it.
            $expected = null;

            if (array_intersect($fields, array_keys(array_filter($arguments, fn ($value) => $value !== null))) === []) {
                return $note;
            }
        }

        return $notes->update(
            $id,
            $this->optionalString($arguments, 'title'),
            $this->optionalString($arguments, 'body'),
            $this->optionalString($arguments, 'folder'),
            $expected,
            $this->optionalString($arguments, 'summary'),
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function addRows(NoteService $notes, array $arguments, bool $byUser): array
    {
        [$note, $ids] = $notes->addRows(
            $this->string($arguments, 'id'),
            $this->rows($arguments, 'rows'),
            $this->optionalString($arguments, 'after_row_id'),
            $this->optionalString($arguments, 'expected_updated_at'),
        );

        return ['row_ids' => $ids, 'note' => $this->shown($note, $byUser)];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    private function strings(array $arguments, string $key, bool $required = true): array
    {
        $value = $arguments[$key] ?? null;
        if ($value === null && ! $required) {
            return [];
        }

        throw_if(! is_array($value) || ! array_is_list($value) || ($required && $value === []), InvalidArgumentException::class, "Argument '{$key}' must be a list of strings.");

        return array_map(function (mixed $item) use ($key): string {
            throw_unless(is_string($item), InvalidArgumentException::class, "Argument '{$key}' must be a list of strings.");

            return $item;
        }, $value);
    }

    /**
     * An object of text values, such as the cells of a row by column name.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, string>
     */
    private function cells(array $arguments, string $key, bool $required = true): array
    {
        $value = $arguments[$key] ?? null;
        if ($value === null && ! $required) {
            return [];
        }

        throw_if(! is_array($value) || ($value !== [] && array_is_list($value)) || ($required && $value === []), InvalidArgumentException::class, "Argument '{$key}' must be an object such as {\"Column\": \"value\"}.");

        $cells = [];
        foreach ($value as $name => $cell) {
            throw_if(! is_scalar($cell) && $cell !== null, InvalidArgumentException::class, "Argument '{$key}' must hold text values only.");

            $cells[(string) $name] = (string) $cell;
        }

        return $cells;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, string>>
     */
    private function rows(array $arguments, string $key, bool $required = true): array
    {
        $value = $arguments[$key] ?? null;
        if ($value === null && ! $required) {
            return [];
        }

        throw_if(! is_array($value) || ! array_is_list($value) || ($required && $value === []), InvalidArgumentException::class, "Argument '{$key}' must be a list of objects such as [{\"Column\": \"value\"}].");

        return array_map(fn (mixed $row): array => $this->cells([$key.' item' => $row], $key.' item'), $value);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>>
     */
    private function list(NoteService $notes, array $arguments): array
    {
        $folder = $this->optionalString($arguments, 'folder');
        $folder = $folder === null ? null : $notes->normalizeFolder($folder);
        $query = $this->optionalString($arguments, 'query');

        return array_values(array_map(
            fn (Note $note): array => $note->toArray(withBody: false),
            array_filter($notes->all(), fn (Note $note): bool => ($folder === null || $note->folder === $folder)
                && ($query === null || $query === '' || mb_stripos($note->title, $query) !== false)),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(NoteService $notes, string $id): array
    {
        if ($notes->delete($id)) {
            return ['deleted' => $id];
        }

        return ['deleted' => false, 'deletion_requested' => $id, 'notice' => 'The note stays until the user approves the deletion in the project TUI\'s Review tab.'];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function string(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? null;
        throw_if(! is_string($value) || trim($value) === '', InvalidArgumentException::class, "Argument '{$key}' is required.");

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function optionalString(array $arguments, string $key): ?string
    {
        if (! array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return null;
        }

        throw_unless(is_string($arguments[$key]), InvalidArgumentException::class, "Argument '{$key}' must be a string.");

        return $arguments[$key];
    }
}
