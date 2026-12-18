<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use App\SecureNotes\Data\Note;

/**
 * What changed between the last reviewed version of a note and the note now, as lines marked '+' (added), '-'
 * (removed) or ' ' (kept): the title, folder and summary, then the body or the table (its columns and one line per
 * row), compared line by line.
 */
final class NoteDiff
{
    /**
     * Above this many lines on either side the texts are not compared line by line, only shown removed and added.
     */
    private const int MAX_LINES = 2000;

    /**
     * @return list<array{0: string, 1: string}> [mark, line]
     */
    public function lines(?Note $before, Note $after): array
    {
        return $this->diff($before === null ? [] : $this->describe($before), $this->describe($after));
    }

    /**
     * @return list<string>
     */
    private function describe(Note $note): array
    {
        $lines = ['Title: '.$note->title, 'Folder: '.($note->folder ?? '(none)'), 'Summary: '.($note->summary ?? ''), ''];
        if ($note->table === null) {
            return [...$lines, ...preg_split('/\R/', $note->body) ?: []];
        }

        $lines[] = 'Columns: '.implode(' | ', $note->table->columns);
        foreach ($note->table->rows as $row) {
            $lines[] = 'Row: '.implode(' | ', $row['cells']);
        }

        return $lines;
    }

    /**
     * A longest-common-subsequence diff.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{0: string, 1: string}>
     */
    private function diff(array $a, array $b): array
    {
        if (count($a) > self::MAX_LINES || count($b) > self::MAX_LINES) {
            return [...array_map(fn (string $line): array => ['-', $line], $a), ...array_map(fn (string $line): array => ['+', $line], $b)];
        }

        $n = count($a);
        $m = count($b);
        $lengths = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lengths[$i][$j] = $a[$i] === $b[$j] ? $lengths[$i + 1][$j + 1] + 1 : max($lengths[$i + 1][$j], $lengths[$i][$j + 1]);
            }
        }

        $lines = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $lines[] = [' ', $a[$i]];
                $i++;
                $j++;
            } elseif ($lengths[$i + 1][$j] >= $lengths[$i][$j + 1]) {
                $lines[] = ['-', $a[$i++]];
            } else {
                $lines[] = ['+', $b[$j++]];
            }
        }

        while ($i < $n) {
            $lines[] = ['-', $a[$i++]];
        }

        while ($j < $m) {
            $lines[] = ['+', $b[$j++]];
        }

        return $lines;
    }
}
