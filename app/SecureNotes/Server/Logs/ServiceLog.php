<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Logs;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The service's log, `<home>/log/securenotes.log`: what the service did and what went wrong. Never a password, a key or note text, and
 * never the parameters of a call.
 */
final readonly class ServiceLog
{
    public function __construct(public string $path) {}

    public function write(string $line): void
    {
        $folder = dirname($this->path);
        if (! is_dir($folder)) {
            @mkdir($folder, 0700, true);
        }
        $new = ! file_exists($this->path);
        $time = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        @file_put_contents($this->path, "[{$time}] {$line}\n", FILE_APPEND | LOCK_EX);
        if ($new) {
            @chmod($this->path, 0600);
        }
    }
}
