<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * A real `securenotes mcp` process, driven as Claude Code drives it: JSON-RPC lines on stdin, answers and
 * notifications on stdout.
 */
final class McpSession
{
    private Process $process;

    private InputStream $input;

    private string $buffer = '';

    private int $nextId = 1;

    /** @var list<array<string, mixed>> notifications seen while waiting for answers */
    public array $notifications = [];

    /** The last line read from stdout, as it came. */
    public string $lastLine = '';

    /**
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public function __construct(string $home, array $arguments = [], array $environment = [])
    {
        Processes::track($home);
        $this->input = new InputStream;
        $this->process = new Process([PHP_BINARY, Processes::binary(), 'mcp', ...$arguments], null, ['SECURENOTES_HOME' => $home, ...$environment], null, null);
        $this->process->setInput($this->input);
        $this->process->start();
    }

    /**
     * Sends initialize and initialized, and returns initialize's result.
     *
     * @return array<string, mixed>
     */
    public function initialize(string $client = 'claude-code', array $capabilities = []): array
    {
        $result = $this->request('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => (object) $capabilities, 'clientInfo' => ['name' => $client, 'version' => '2.1']]);
        $this->notify('notifications/initialized');

        return $result['result'];
    }

    /**
     * The answer to a request exactly as it came on stdout (JSON text).
     *
     * @param  array<string, mixed>|object  $params
     */
    public function rawRequest(string $method, array|object $params = []): string
    {
        $this->request($method, $params);

        return $this->lastLine;
    }

    /**
     * @param  array<string, mixed>|object  $params
     * @return array<string, mixed> the whole answer (result or error)
     */
    public function request(string $method, array|object $params = [], float $timeout = 20.0): array
    {
        $id = $this->nextId++;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);

        $deadline = microtime(true) + $timeout;
        while (true) {
            $message = $this->receive(max(0.0, $deadline - microtime(true)));
            if ($message === null) {
                throw new RuntimeException("No answer to {$method} within {$timeout} s. stderr: ".$this->process->getErrorOutput());
            }
            if (($message['id'] ?? null) === $id) {
                return $message;
            }
            $this->notifications[] = $message;
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> the tool result
     */
    public function call(string $tool, array $arguments = [], float $timeout = 20.0): array
    {
        $answer = $this->request('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $timeout);
        if (isset($answer['error'])) {
            throw new RuntimeException("{$tool} failed: ".json_encode($answer['error']));
        }

        return $answer['result'];
    }

    public function text(string $tool, array $arguments = []): string
    {
        return (string) ($this->call($tool, $arguments)['content'][0]['text'] ?? '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function tools(): array
    {
        return $this->request('tools/list')['result']['tools'];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function notify(string $method, array $params = []): void
    {
        $this->send(['jsonrpc' => '2.0', 'method' => $method, ...($params === [] ? [] : ['params' => $params])]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    public function send(array $message): void
    {
        $this->input->write(json_encode($message, JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * @return array<string, mixed>|null the next message on stdout
     */
    public function receive(float $timeout = 5.0): ?array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            if (($end = strpos($this->buffer, "\n")) !== false) {
                $line = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 1);
                $this->lastLine = $line;
                $message = json_decode($line, true);
                if (! is_array($message)) {
                    throw new RuntimeException("Not JSON on stdout: {$line}");
                }

                return $message;
            }
            if (microtime(true) >= $deadline || ! $this->process->isRunning() && $this->process->getIncrementalOutput() === '') {
                return null;
            }
            $this->buffer .= $this->process->getIncrementalOutput();
            usleep(5_000);
        }
    }

    /**
     * Waits for a notification with this method.
     *
     * @return array<string, mixed>|null
     */
    public function notification(string $method, float $timeout = 5.0): ?array
    {
        foreach ($this->notifications as $index => $notification) {
            if (($notification['method'] ?? null) === $method) {
                unset($this->notifications[$index]);
                $this->notifications = array_values($this->notifications);

                return $notification;
            }
        }
        $deadline = microtime(true) + $timeout;
        while (($message = $this->receive(max(0.0, $deadline - microtime(true)))) !== null) {
            if (($message['method'] ?? null) === $method) {
                return $message;
            }
            $this->notifications[] = $message;
        }

        return null;
    }

    public function close(): void
    {
        $this->input->close();
        GatewayProcesses::waitFor(fn (): bool => ! $this->process->isRunning(), 5.0);
        if ($this->process->isRunning()) {
            $this->process->stop(1);
        }
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function stderr(): string
    {
        return $this->process->getErrorOutput();
    }

    public function __destruct()
    {
        if ($this->process->isRunning()) {
            $this->process->stop(1);
        }
    }
}
