<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

use App\SecureNotes\Support\Excerpt;
use LogicException;

/**
 * A note: markdown text, or a table of text cells. Both have a title, an optional folder (the virtual path) and a
 * summary for the notes index. A note an AI wrote through a project carries a review until the user approves it; a
 * note an AI wrote straight on a space (no review) carries that AI's name until the user changes it (`aiWriter`), so a
 * later reader knows the text came from an AI.
 */
final readonly class Note
{
    public const string TYPE = 'note';

    public const string MARKDOWN = 'markdown';

    public const string TABLE = 'table';

    public const int MAX_SUMMARY = 300;

    public function __construct(
        public string $id,
        public string $title,
        public ?string $folder,
        public string $body,
        public string $createdAt,
        public string $updatedAt,
        public ?string $summary = null,
        public ?Table $table = null,
        public ?NoteReview $review = null,
        public ?string $aiWriter = null,
    ) {}

    /**
     * Notes stored before tables existed have no format and are markdown.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $id, array $data): self
    {
        return new self(
            id: $id,
            title: (string) ($data['title'] ?? ''),
            folder: isset($data['folder']) && $data['folder'] !== '' ? (string) $data['folder'] : null,
            body: (string) ($data['body'] ?? ''),
            createdAt: (string) ($data['created_at'] ?? ''),
            updatedAt: (string) ($data['updated_at'] ?? ''),
            summary: Excerpt::cleanSummary(is_string($data['summary'] ?? null) ? $data['summary'] : null),
            table: ($data['format'] ?? self::MARKDOWN) === self::TABLE && is_array($data['table'] ?? null) ? Table::fromStored($data['table']) : null,
            review: is_array($data['review'] ?? null) ? NoteReview::fromArray($data['review']) : null,
            aiWriter: is_string($data['ai_writer'] ?? null) && $data['ai_writer'] !== '' ? $data['ai_writer'] : null,
        );
    }

    public function isReviewed(): bool
    {
        return $this->review === null;
    }

    /**
     * Tells this exact note, with its review, from the note after any change: the user approves or reverts only the
     * version their screen showed.
     */
    public function version(): string
    {
        return hash('sha256', (string) json_encode([$this->snapshot(), $this->review?->toArray()], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public function withReview(?NoteReview $review): self
    {
        return new self($this->id, $this->title, $this->folder, $this->body, $this->createdAt, $this->updatedAt, $this->summary, $this->table, $review, $this->aiWriter);
    }

    public function withAiWriter(?string $client): self
    {
        return new self($this->id, $this->title, $this->folder, $this->body, $this->createdAt, $this->updatedAt, $this->summary, $this->table, $this->review, $client);
    }

    /**
     * The note as stored, without its review: what a review keeps as the last reviewed version.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $stored = $this->toStored();
        unset($stored['review']);

        return $stored;
    }

    /**
     * All of its text, for the checks on what an AI writes.
     */
    public function text(): string
    {
        $cells = $this->table === null ? [] : [...$this->table->columns, ...array_merge(...array_column($this->table->rows, 'cells') ?: [[]])];

        return implode("\n", [$this->title, (string) $this->folder, (string) $this->summary, $this->body, ...$cells]);
    }

    public function format(): string
    {
        return $this->table === null ? self::MARKDOWN : self::TABLE;
    }

    /**
     * The table of a table note.
     *
     * @throws LogicException for a markdown note
     */
    public function tableOf(): Table
    {
        return $this->table ?? throw new LogicException("'{$this->title}' is not a table.");
    }

    public function isTable(): bool
    {
        return $this->table !== null;
    }

    /**
     * What is stored in the vault. The id is the file name, so it is not repeated inside.
     *
     * @return array<string, mixed>
     */
    public function toStored(): array
    {
        return [
            'type' => self::TYPE,
            'format' => $this->format(),
            'title' => $this->title,
            'folder' => $this->folder,
            'summary' => $this->summary,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ] + ($this->table === null ? ['body' => $this->body] : ['table' => $this->table->toStored()])
            + ($this->review === null ? [] : ['review' => $this->review->toArray()])
            + ($this->aiWriter === null ? [] : ['ai_writer' => $this->aiWriter]);
    }

    /**
     * Who wrote an unreviewed text: an AI that wrote straight on a space (the client name it reported).
     *
     * @return array<string, string>
     */
    private function provenance(): array
    {
        return $this->review === null && $this->aiWriter !== null ? ['written_by_ai' => $this->aiWriter] : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(bool $withBody = true): array
    {
        $data = [
            'id' => $this->id,
            'format' => $this->format(),
            'title' => $this->title,
            'folder' => $this->folder,
            'path' => $this->path(),
            'summary' => $this->summary,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ] + $this->shape() + ($this->review === null ? [] : ['review' => $this->review->forAi()]) + $this->provenance();

        if (! $withBody) {
            return $data;
        }

        return $data + ($this->table === null ? ['body' => $this->body] : ['table' => $this->table->forAi()]);
    }

    /**
     * One line for notes_index: what the note holds, from its summary or else the start of its text (for a table:
     * its columns).
     *
     * @return array<string, mixed>
     */
    public function indexEntry(): array
    {
        $excerpt = $this->table === null ? Excerpt::of($this->body) : 'Table with columns: '.implode(', ', $this->table->columns);

        return [
            'id' => $this->id,
            'format' => $this->format(),
            'path' => $this->path(),
            'summary' => $this->summary ?? $excerpt,
            'summary_is_excerpt' => $this->summary === null,
        ] + $this->shape() + [
            'updated_at' => $this->updatedAt,
        ] + ($this->review === null ? [] : ['unreviewed' => $this->review->status, 'written_by' => $this->review->by]) + $this->provenance();
    }

    public function path(): string
    {
        return $this->folder === null ? $this->title : $this->folder.'/'.$this->title;
    }

    /**
     * For a table: its columns and how many rows it has.
     *
     * @return array<string, mixed>
     */
    private function shape(): array
    {
        return $this->table === null ? [] : ['columns' => $this->table->columns, 'row_count' => count($this->table->rows)];
    }
}
