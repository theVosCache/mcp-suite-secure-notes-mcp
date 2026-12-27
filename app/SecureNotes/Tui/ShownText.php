<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui;

/**
 * Text as a terminal may show it. Notes, client names and reasons can come from an AI: a control sequence in them could
 * change the terminal, or move and turn text around in the very screen the user approves from.
 */
final class ShownText
{
    /** Stands where a character was that must not reach the terminal, so the user sees that there was one. */
    private const string MARK = "\u{FFFD}";

    public static function clean(string $text): string
    {
        return implode('', array_map(self::character(...), mb_str_split(mb_scrub($text))));
    }

    /**
     * One character: a control character (C0, C1, DEL) or one that turns the writing direction becomes a mark; a tab or
     * a line break a space.
     */
    public static function character(string $char): string
    {
        $code = mb_ord($char);

        return match (true) {
            $code === 0x09, $code === 0x0A => ' ',
            $code < 0x20, $code >= 0x7F && $code <= 0x9F,
            // What turns the writing direction, or ends a line.
            $code === 0x061C, $code === 0x200E, $code === 0x200F,
            $code >= 0x2028 && $code <= 0x202E, $code >= 0x2066 && $code <= 0x2069 => self::MARK,
            default => $char,
        };
    }

    /**
     * Wraps text by display width, on grapheme boundaries (never inside a character, also in a long word or text
     * without spaces), so the text the user approves is shown as it is.
     *
     * @return non-empty-list<string>
     */
    public static function wrap(string $text, int $width): array
    {
        $lines = [];
        foreach (explode("\n", str_replace(["\r\n", "\t"], ["\n", '    '], $text)) as $line) {
            array_push($lines, ...self::wrapLine($line, max(2, $width)));
        }

        return $lines;
    }

    /**
     * Cuts one line at the width of the pane, not at words, and keeps its spaces.
     *
     * @return non-empty-list<string>
     */
    public static function cut(string $line, int $width): array
    {
        preg_match_all('/\X/u', $line, $graphemes);
        $lines = [''];
        $used = 0;
        foreach ($graphemes[0] as $grapheme) {
            $wide = mb_strwidth($grapheme);
            if ($used > 0 && $used + $wide > $width) {
                $lines[] = '';
                $used = 0;
            }
            $lines[array_key_last($lines)] .= $grapheme;
            $used += $wide;
        }

        return $lines;
    }

    /**
     * @return non-empty-list<string>
     */
    private static function wrapLine(string $line, int $width): array
    {
        $lines = [];
        $current = '';
        foreach (preg_split('/(\s+)/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strwidth($current.$word) <= $width) {
                $current .= $word;

                continue;
            }
            if (trim($current) !== '') {
                $lines[] = rtrim($current);
            }
            $current = '';
            if (trim($word) === '') {
                continue;
            }
            // A word wider than the pane is cut between graphemes.
            preg_match_all('/\X/u', $word, $graphemes);
            foreach ($graphemes[0] as $grapheme) {
                if ($current !== '' && mb_strwidth($current.$grapheme) > $width) {
                    $lines[] = $current;
                    $current = '';
                }
                $current .= $grapheme;
            }
        }
        if ($current !== '' || $lines === []) {
            $lines[] = rtrim($current);
        }

        return $lines;
    }
}
