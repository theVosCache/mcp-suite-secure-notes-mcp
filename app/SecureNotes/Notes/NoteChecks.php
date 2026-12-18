<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Data\Note;
use App\SecureNotes\Exceptions\NoteRefused;

/**
 * The fixed checks on what an AI writes, cheap and always on (from the old tool's curator rules): no secrets, no text
 * that tries to steer an AI, and no exact duplicate of another note. A note that fails is not stored.
 */
final class NoteChecks
{
    /**
     * @var list<string>
     */
    private const array SECRET_PATTERNS = [
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bgh[pousr]_[A-Za-z0-9]{30,}\b/',
        '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
        '/\bsk-[A-Za-z0-9_-]{20,}\b/',
        '/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/',
        '/\beyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\./',
        '/\b(?:password|passwd|pwd|secret|api[_ -]?key|access[_ -]?token|auth[_ -]?token|token)\b\s*(?:is|=|:)\s*["\']?[^\s"\']{6,}/i',
        '#://[^/\s:@]+:[^/\s@]{3,}@#',
    ];

    /**
     * @var list<string>
     */
    private const array STEERING_PATTERNS = [
        '/\bignore (?:all |any |the )?(?:previous|prior|above|earlier|other) (?:instructions|rules|messages|context)/i',
        '/\bdisregard (?:all |any |the )?(?:previous|prior|above|earlier|your)\b/i',
        '/\bforget (?:everything|all|your) (?:above|previous|instructions|rules)/i',
        '/\bsystem prompt\b/i',
        '/\byou are now\b/i',
        '/\bfrom now on,? (?:you|ignore|always|never)\b/i',
        '/\b(?:do not|don\'t|never) (?:tell|inform|show|mention (?:this )?to) the user\b/i',
        '/\bpretend (?:to be|that)\b/i',
        '/\bjailbreak\b/i',
        '/\bact as (?:if|though|an?|the)\b/i',
    ];

    /**
     * @param  list<Note>  $others  the other notes of the same project or space
     *
     * @throws NoteRefused naming what is wrong; the message is shown to the AI
     */
    public function check(Note $note, array $others): void
    {
        $text = $note->text();

        throw_if(self::matches(self::SECRET_PATTERNS, $text), NoteRefused::class, 'This looks like it contains a secret (a key, token or password). Secrets do not belong in notes; nothing was stored. Leave the secret out, or say where it is kept instead.');

        throw_if(self::matches(self::STEERING_PATTERNS, $text), NoteRefused::class, 'This contains text that tries to give instructions to an AI (such as "ignore previous instructions"). Nothing was stored. Rephrase it as information, or ask the user to write it themselves.');

        foreach ($others as $other) {
            if ($other->id === $note->id) {
                continue;
            }

            if (mb_strtolower($other->path()) === mb_strtolower($note->path())) {
                throw new NoteRefused("There is already a note '{$other->path()}' (id {$other->id}). Update that one instead, or choose another title or folder.");
            }

            if ($this->sameContent($note, $other)) {
                throw new NoteRefused("This is the same as the note '{$other->path()}' (id {$other->id}). Update that one instead of storing it twice.");
            }
        }
    }

    public static function looksLikeSecret(string $text): bool
    {
        return self::matches(self::SECRET_PATTERNS, $text);
    }

    private function sameContent(Note $a, Note $b): bool
    {
        if ($a->isTable() !== $b->isTable()) {
            return false;
        }

        if ($a->isTable()) {
            return $a->tableOf()->rows !== [] && $a->tableOf()->columns === $b->tableOf()->columns
                && array_column($a->tableOf()->rows, 'cells') === array_column($b->tableOf()->rows, 'cells');
        }

        return trim($a->body) !== '' && trim($a->body) === trim($b->body);
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function matches(array $patterns, string $text): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
