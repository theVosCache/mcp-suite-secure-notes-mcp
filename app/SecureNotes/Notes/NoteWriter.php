<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

/**
 * Who writes a note, which decides its review: the user (in a TUI or the CLI: reviewed at once), an AI working straight on a
 * space (the review stays as it was) or an AI working through a project (unreviewed until the user approves).
 */
final readonly class NoteWriter
{
    private const string USER = 'user';

    private const string AI = 'ai';

    private const string AI_THROUGH_PROJECT = 'ai_through_project';

    private function __construct(
        private string $kind,
        public string $client = '',
    ) {}

    public static function user(): self
    {
        return new self(self::USER);
    }

    public static function ai(string $client): self
    {
        return new self(self::AI, $client);
    }

    public static function aiThroughProject(string $client): self
    {
        return new self(self::AI_THROUGH_PROJECT, $client);
    }

    public function isUser(): bool
    {
        return $this->kind === self::USER;
    }

    public function needsReview(): bool
    {
        return $this->kind === self::AI_THROUGH_PROJECT;
    }
}
