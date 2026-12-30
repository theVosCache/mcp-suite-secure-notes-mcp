<?php

declare(strict_types=1);

namespace App\SecureNotes\Lifecycle;

use TheVosCache\McpSuite\Common\Update\AfterUpdate;
use TheVosCache\McpSuite\Service\Client\ServiceStopper;
use TheVosCache\McpSuite\Service\Client\StopResult;
use TheVosCache\McpSuite\Service\Server\OwnFile;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use Throwable;

/**
 * After self-update: stops the running service, so the next command or MCP call starts the new version. Stopping it
 * wipes every key it holds (open TUIs show their lock screen again), which the message says. A service also stops by
 * itself when its PHAR is replaced; this does not wait for that, and it knows how it ended.
 */
final class StopServiceAfterUpdate implements AfterUpdate
{
    private StopResult $result = StopResult::NotRunning;

    private int $unlocked = 0;

    public function __construct(private readonly ServiceDefinition $definition) {}

    public function prepare(): void
    {
        // Classes still load after the swap: the service package holds the old PHAR from the start, and here once more
        // because everything below depends on it.
        OwnFile::hold();
    }

    public function afterSwap(): void
    {
        $this->unlocked = $this->countUnlocked();
        try {
            // Follows the process that runs now: a new version that launchd starts right after is not taken for it.
            $this->result = (new ServiceStopper($this->definition))->stop();
        } catch (Throwable) {
            $this->result = StopResult::StillRunning;
        }
    }

    public function message(): string
    {
        return match ($this->result) {
            StopResult::NotRunning => '',
            StopResult::StillRunning => 'The securenotes service could not be stopped: the old version still runs and keeps what is unlocked. Stop it with `securenotes serve:stop`; the next command starts the new version.'."\n",
            StopResult::Stopped => 'Stopped the securenotes service; the next command or MCP call starts the new version.'
                .($this->unlocked === 0 ? '' : " It locked {$this->unlocked} unlocked project(s) or space(s) first: unlock them again in their TUI.")
                .' Access tokens ended with it: an AI asks again.'."\n",
        };
    }

    private function countUnlocked(): int
    {
        if (! file_exists($this->definition->socketPath())) {
            return 0;
        }
        try {
            $client = $this->definition->client(['client' => 'cli', 'name' => 'securenotes self-update'], false);
            $containers = $client->call('status')['containers'] ?? [];
            $client->close();
        } catch (Throwable) {
            return 0;
        }

        return count(array_filter($containers, fn (array $container): bool => $container['protection'] !== 'none' && ! $container['locked']));
    }
}
