<?php

declare(strict_types=1);

namespace App\SecureNotes\Support;

/**
 * A short plain-text start of a markdown text, for an index entry when nobody wrote a summary.
 */
final class Excerpt
{
    public static function of(string $text, int $max = 200): string
    {
        $lines = [];
        $inFence = false;

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (preg_match('/^\s*(```|~~~)/u', $line) === 1) {
                $inFence = ! $inFence;

                continue;
            }

            if ($inFence) {
                continue;
            }

            // Headings, quotes, list markers and table bars say nothing on their own.
            $line = (string) preg_replace('/^\s*(#{1,6}\s+|>\s?|[-*+]\s+(\[[ xX]\]\s+)?|\d+[.)]\s+|\|)/u', '', $line);
            $line = str_replace(['**', '__', '`', '|'], ['', '', '', ' '], $line);
            $line = (string) preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $line);

            if (trim($line) !== '' && preg_match('/^[\s:-]+$/u', $line) !== 1) {
                $lines[] = trim($line);
            }
        }

        $plain = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $lines)));
        if (mb_strlen($plain) <= $max) {
            return $plain;
        }

        $cut = mb_substr($plain, 0, $max);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > (int) ($max * 0.6)) {
            $cut = mb_substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:-').'…';
    }

    /**
     * A summary as typed: trimmed, whitespace on one line, null when empty.
     */
    public static function cleanSummary(?string $summary): ?string
    {
        if ($summary === null) {
            return null;
        }

        $summary = trim((string) preg_replace('/\s+/u', ' ', $summary));

        return $summary === '' ? null : $summary;
    }
}
