<?php

declare(strict_types=1);

namespace App\Tui;

use TheVosCache\McpSuite\Service\Client\ServiceClient;
use Throwable;

/**
 * A screen's backend on the service API: one client connection, subscribed to every event. For a container TUI
 * this connection is what holds its unlocked keys in the service: when it ends, they are let go.
 */
final class ApiBackend implements Backend
{
    private bool $subscribed = false;

    public function __construct(private readonly ServiceClient $client) {}

    public function call(string $method, array $params = []): array
    {
        $this->subscribe();

        return $this->client->call($method, $params);
    }

    public function events(): array
    {
        $this->subscribe();
        $events = [];
        try {
            while (($event = $this->client->nextEvent(0.001)) !== null) {
                $events[] = $event;
            }
        } catch (Throwable) {
            $this->subscribed = false; // the service restarted: subscribe again on the next call
        }

        return $events;
    }

    private function subscribe(): void
    {
        if ($this->subscribed) {
            return;
        }
        $this->subscribed = true;
        try {
            $this->client->call('subscribe', ['events' => ['*']]);
        } catch (Throwable) {
            $this->subscribed = false;
        }
    }
}
