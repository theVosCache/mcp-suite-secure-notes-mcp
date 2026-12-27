<?php

declare(strict_types=1);

namespace App\SecureNotes\Support;

/**
 * A service answer as the text an AI receives from a tool. The Notes Index tab shows the same, letter for letter.
 */
final class AiJson
{
    /**
     * @param  array<string, mixed>  $answer
     */
    public static function encode(array $answer): string
    {
        return (string) json_encode($answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
