<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui\Dashboard;

use App\SecureNotes\Enums\Protection;
use Illuminate\Support\Facades\Date;

/**
 * Small text helpers the dashboard's tabs share.
 */
final class Format
{
    /** In front of what is open in a viewer. */
    public const string OPEN = '●';

    public static function ago(?string $moment): string
    {
        return $moment === null ? 'never' : Date::parse($moment)->diffForHumans();
    }

    public static function count(int $number, string $what): string
    {
        return "{$number} {$what}".($number === 1 ? '' : 's');
    }

    public static function protection(string $protection): string
    {
        return Protection::tryFrom($protection)?->label() ?? $protection;
    }

    /**
     * Pads or cuts to a width in columns, so what follows lines up.
     */
    public static function column(string $text, int $width): string
    {
        $text = mb_strwidth($text) > $width ? mb_strimwidth($text, 0, $width - 1).'…' : $text;

        return $text.str_repeat(' ', max(0, $width - mb_strwidth($text)));
    }
}
