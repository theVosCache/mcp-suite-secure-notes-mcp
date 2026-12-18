<?php

declare(strict_types=1);

namespace App\SecureNotes\Data;

/**
 * Why a note waits for the user: an AI created it (new), changed it (changed) or asked to delete it (delete) through
 * a project. Keeps who did it, when, and the last reviewed version of the note ($previous, as stored; null for a new
 * note), so the TUI can show what changed and revert it. A note without a review is reviewed.
 */
final readonly class NoteReview
{
    public const string NEW = 'new';

    public const string CHANGED = 'changed';

    public const string DELETE = 'delete';

    /**
     * @param  array<string, mixed>|null  $previous
     */
    public function __construct(
        public string $status,
        public string $by,
        public string $at,
        public ?array $previous = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): ?self
    {
        $status = $data['status'] ?? null;
        if (! in_array($status, [self::NEW, self::CHANGED, self::DELETE], true)) {
            return null;
        }

        return new self($status, (string) ($data['by'] ?? ''), (string) ($data['at'] ?? ''), is_array($data['previous'] ?? null) ? $data['previous'] : null);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'by' => $this->by, 'at' => $this->at, 'previous' => $this->previous];
    }

    /**
     * What an AI is told about it.
     *
     * @return array{status: string, written_by: string, at: string, notice: string}
     */
    public function forAi(): array
    {
        return [
            'status' => $this->status,
            'written_by' => $this->by,
            'at' => $this->at,
            'notice' => match ($this->status) {
                self::DELETE => 'An AI asked to delete this note; the user has not decided yet. Do not rely on it without asking the user.',
                default => 'Unreviewed: written by an AI and not yet approved by the user. Confirm with the user before you rely on anything from it.',
            },
        ];
    }

    public function label(): string
    {
        return match ($this->status) {
            self::NEW => 'new',
            self::CHANGED => 'changed',
            default => 'delete requested',
        };
    }
}
