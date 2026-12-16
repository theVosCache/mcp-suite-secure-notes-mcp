<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The lasting log of AI calls (decision 13): `<home>/log.jsonl`, one JSON line per call from an `mcp` client. It holds
 * the client name (self-reported, not trusted), the method, the target container, whether it worked and the time;
 * never the arguments or the result.
 */
final readonly class CallLog
{
    public function __construct(public string $path) {}

    public function write(string $client, string $method, string $target, bool $ok): void
    {
        $new = ! file_exists($this->path);
        $line = json_encode([
            'time' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'client' => $client,
            'method' => $method,
            'target' => $target,
            'ok' => $ok,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        @file_put_contents($this->path, $line."\n", FILE_APPEND | LOCK_EX);
        if ($new) {
            @chmod($this->path, 0600);
        }
    }
}
