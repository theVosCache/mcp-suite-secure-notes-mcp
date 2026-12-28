<?php

declare(strict_types=1);

namespace Tests\Support;

use App\SecureNotes\Server\SecureNotesService;
use RuntimeException;
use Symfony\Component\Process\Process;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * Real securenotes processes in a test's home: the service, the CLI, and clients of the service's socket. Everything
 * started here is stopped after the test.
 */
final class Processes
{
    /** @var list<Process> */
    private static array $started = [];

    /** @var list<string> homes whose service may have been started detached */
    private static array $homes = [];

    /**
     * Remember a home whose service a process may start, so it is stopped after the test.
     */
    public static function track(string $home): void
    {
        self::$homes[] = $home;
    }

    public static function binary(): string
    {
        return dirname(__DIR__, 2).'/securenotes';
    }

    public static function socket(string $home): string
    {
        return $home.'/run/securenotes.sock';
    }

    /**
     * @param  array<string, string>  $environment
     */
    public static function serve(string $home, array $environment = []): Process
    {
        $process = new Process([PHP_BINARY, self::binary(), 'serve:start'], null, ['SECURENOTES_HOME' => $home, ...$environment]);
        $process->start();
        self::$started[] = $process;
        self::$homes[] = $home;
        self::waitFor(fn (): bool => self::listens($home) || ! $process->isRunning(), 10.0);
        if (! $process->isRunning()) {
            throw new RuntimeException('The service did not start: '.$process->getErrorOutput().$process->getOutput());
        }

        return $process;
    }

    /**
     * Whether the service answers a connection: its socket file is there a moment before it listens.
     */
    private static function listens(string $home): bool
    {
        $stream = file_exists(self::socket($home)) ? @stream_socket_client('unix://'.self::socket($home), $code, $error, 1.0) : false;
        if ($stream === false) {
            return false;
        }
        fclose($stream);

        return true;
    }

    /**
     * Runs the CLI to its end.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public static function cli(string $home, array $arguments, array $environment = [], ?string $input = null): Process
    {
        self::$homes[] = $home;
        $process = new Process([PHP_BINARY, self::binary(), ...$arguments], null, ['SECURENOTES_HOME' => $home, ...$environment], $input, 60);
        $process->run();

        return $process;
    }

    /**
     * Starts the CLI without waiting for it.
     *
     * @param  list<string>  $arguments
     */
    public static function startCli(string $home, array $arguments): Process
    {
        self::$homes[] = $home;
        $process = new Process([PHP_BINARY, self::binary(), ...$arguments], null, ['SECURENOTES_HOME' => $home], null, 60);
        $process->start();
        self::$started[] = $process;

        return $process;
    }

    /**
     * A client of the running service (never starts it).
     *
     * @param  array<string, mixed>  $identity
     */
    public static function client(string $home, string $kind = 'cli', array $identity = []): ServiceClient
    {
        return new ServiceClient(self::socket($home), ['client' => $kind, 'name' => 'test', ...$identity], SecureNotesService::API, null, 'securenotes');
    }

    /**
     * Sends raw lines on a new connection and returns the answers, one per line sent.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function raw(string $home, array $messages): array
    {
        $stream = stream_socket_client('unix://'.self::socket($home), $errno, $error, 2);
        if ($stream === false) {
            throw new RuntimeException("Cannot connect: {$error}");
        }
        stream_set_timeout($stream, 5);
        $answers = [];
        foreach ($messages as $message) {
            fwrite($stream, json_encode($message)."\n");
            $line = fgets($stream);
            $answers[] = $line === false ? [] : (array) json_decode($line, true);
        }
        fclose($stream);

        return $answers;
    }

    public static function stopAll(): void
    {
        foreach (array_unique(self::$homes) as $home) {
            if (file_exists(self::socket($home))) {
                try {
                    $client = self::client($home);
                    $client->call('service.stop', [], 3);
                    $client->close();
                } catch (RuntimeException|ServiceError) {
                    // gone already
                }
            }
        }
        foreach (self::$started as $process) {
            try {
                $process->wait();
            } catch (RuntimeException) {
                // timed out
            }
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        self::waitFor(fn (): bool => array_filter(array_unique(self::$homes), fn (string $home): bool => self::lockHeld($home)) === [], 5.0);
        self::$started = [];
        self::$homes = [];
    }

    public static function waitFor(callable $condition, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            usleep(20_000);
        }

        return (bool) $condition();
    }

    private static function lockHeld(string $home): bool
    {
        $path = $home.'/run/securenotes.lock';
        if (! file_exists($path)) {
            return false;
        }
        $lock = fopen($path, 'c');
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);

        return ! $free;
    }
}
