<?php

declare(strict_types=1);

namespace App\SecureNotes\Notes;

use InvalidArgumentException;

/**
 * The confirmation tokens of tools that preview a change before they make it. Called without a token, such a tool
 * changes nothing and returns a preview with a token; called again with the same arguments and that token, it makes
 * exactly the previewed change.
 *
 * A token is bound to the tool, the AI client, the change (a hash of it) and the state the preview was based on (a
 * hash as well), lives TTL_SECONDS and works once. Only hashes are kept, in the service's memory, so tokens end with the
 * service and hold nothing that was decrypted.
 */
final class ChangeConfirmations
{
    public const int TTL_SECONDS = 600;

    /**
     * @var array<string, array{tool: string, client: string, change: string, base: string, expires: int}>
     */
    private array $tokens = [];

    /**
     * @param  array<array-key, mixed>  $change  the normalised change, the same for the same arguments
     * @param  string  $base  a hash of what the change is based on
     */
    public function issue(string $tool, string $client, array $change, string $base): string
    {
        $this->forgetExpired();
        $token = bin2hex(random_bytes(16));
        $this->tokens[$token] = [
            'tool' => $tool,
            'client' => $client,
            'change' => self::hash($change),
            'base' => $base,
            'expires' => now()->getTimestamp() + self::TTL_SECONDS,
        ];

        return $token;
    }

    /**
     * Takes the token out before anything is checked, so it never works twice, also when this use is refused.
     *
     * @param  array<array-key, mixed>  $change  the change as planned again now
     * @return string the base the preview was taken against
     *
     * @throws InvalidArgumentException when the token is unknown, expired, used or issued for something else
     */
    public function consume(string $token, string $tool, string $client, array $change): string
    {
        $this->forgetExpired();
        $record = $this->tokens[$token] ?? null;
        unset($this->tokens[$token]);

        throw_if($record === null, InvalidArgumentException::class, 'This confirmation is unknown, expired or was already used. Ask for a new preview.');

        throw_if($record['tool'] !== $tool || $record['client'] !== $client || $record['change'] !== self::hash($change), InvalidArgumentException::class, 'This confirmation belongs to a different change. Ask for a new preview.');

        return $record['base'];
    }

    /**
     * A hash of a value as JSON with the object keys sorted at every level (list order kept).
     */
    public static function hash(mixed $value): string
    {
        return hash('sha256', (string) json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }

    private function forgetExpired(): void
    {
        $now = now()->getTimestamp();
        $this->tokens = array_filter($this->tokens, fn (array $record): bool => $record['expires'] > $now);
    }
}
