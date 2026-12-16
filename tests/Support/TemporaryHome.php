<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Env;

/**
 * A temporary home folder for one test: SECURENOTES_HOME points at it, so nothing a test does reaches the real
 * ~/.securenotes. Short paths under /tmp, because a Unix socket path must stay under about 100 bytes.
 */
final class TemporaryHome
{
    private static ?string $current = null;

    public static function use(): string
    {
        self::forget();
        $folder = realpath(sys_get_temp_dir()).'/sn-'.bin2hex(random_bytes(4));
        if (strlen($folder) > 60) {
            $folder = '/tmp/sn-'.bin2hex(random_bytes(4));
        }
        mkdir($folder, 0700, true);
        self::$current = $folder;
        self::set('SECURENOTES_HOME', $folder);

        return $folder;
    }

    public static function forget(): void
    {
        if (self::$current !== null && is_dir(self::$current)) {
            exec('rm -rf '.escapeshellarg(self::$current));
        }
        self::$current = null;
        self::set('SECURENOTES_HOME', null);
    }

    private static function set(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
        Env::getRepository()->clear($key);
        if ($value !== null) {
            Env::getRepository()->set($key, $value);
        }
    }
}
