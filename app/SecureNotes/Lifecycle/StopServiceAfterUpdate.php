<?php

declare(strict_types=1);

namespace App\SecureNotes\Lifecycle;

use Illuminate\Support\Sleep;
use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use Throwable;

/**
 * After self-update: stops the running service, so the next command or MCP call starts the new version. Stopping it
 * wipes every key it holds (open TUIs show their lock screen again), which the message says. The connection is opened
 * before the swap: after it, only code that is already loaded may run.
 */
final class StopServiceAfterUpdate implements AfterUpdate
{
    private ?ServiceClient $client = null;

    private bool $stopped = false;

    private int $unlocked = 0;

    private bool $wasRunning = false;

    private string $socketPath = '';

    public function __construct(private readonly ServiceDefinition $definition) {}

    public function prepare(): void
    {
        $this->socketPath = $this->definition->socketPath();
        // Loaded now: after the swap, only classes that are already loaded may be used.
        class_exists(Sleep::class);
        if (! file_exists($this->socketPath)) {
            return;
        }
        $this->wasRunning = true;
        try {
            $client = $this->definition->client(['client' => 'cli', 'name' => 'securenotes self-update'], false);
            $status = $client->call('status');
            $this->unlocked = count(array_filter($status['containers'] ?? [], fn (array $container): bool => $container['protection'] !== 'none' && ! $container['locked']));
            $this->client = $client;
        } catch (Throwable) {
            $this->client = null;
        }
    }

    public function afterSwap(): void
    {
        if (! $this->client instanceof ServiceClient) {
            // Something may have started the old version during the download: the message then says that it still runs.
            $this->wasRunning = $this->wasRunning || file_exists($this->socketPath);

            return;
        }
        try {
            $this->client->call('service.stop', [], 30.0);
            $this->stopped = true;
        } catch (Throwable) {
            // After the swap the call can fail on a class the new PHAR holds, while the service did stop. The socket
            // going away says so (only built-in functions and classes loaded before the swap).
            $deadline = microtime(true) + 15.0;
            while (file_exists($this->socketPath) && microtime(true) < $deadline) {
                Sleep::usleep(100_000);
            }
            $this->stopped = ! file_exists($this->socketPath);
        }
    }

    public function message(): string
    {
        if ($this->wasRunning && ! $this->stopped) {
            return 'The securenotes service could not be stopped: the old version still runs and keeps what is unlocked. Stop it with `securenotes serve:stop`; the next command starts the new version.'."\n";
        }
        if (! $this->stopped) {
            return '';
        }

        return 'Stopped the securenotes service; the next command or MCP call starts the new version.'
            .($this->unlocked === 0 ? '' : " It locked {$this->unlocked} unlocked project(s) or space(s) first: unlock them again in their TUI.")
            .' Access tokens ended with it: an AI asks again.'."\n";
    }
}
