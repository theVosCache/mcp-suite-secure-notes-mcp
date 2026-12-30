<?php

declare(strict_types=1);

namespace App\SecureNotes\Tui;

use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use Throwable;

/**
 * A screen's backend on the service API: one client connection, subscribed to every event. For a container TUI
 * this connection is what holds its unlocked keys in the service: when it ends, they are let go.
 */
final class ApiBackend implements Backend
{
    /** An event a screen gets when its connection was lost (and made again): what it showed may be stale. */
    public const string CONNECTION_LOST = 'connection.lost';

    private bool $subscribed = false;

    private bool $lost = false;

    /** Nothing answered: only a call tries to connect again, so one tick does not wait for that twice. */
    private bool $down = false;

    public function __construct(private readonly ServiceClient $client)
    {
        // A new connection (the service restarted, or the socket broke) has no subscription and no opened container.
        $client->onReconnect(function (): void {
            $this->lost = true;
            $this->subscribed = false;
        });
    }

    public function call(string $method, array $params = []): array
    {
        $this->subscribe();
        $this->down = false;

        return $this->client->call($method, $params);
    }

    public function events(): array
    {
        if ($this->down) {
            return [];
        }
        $events = [];
        try {
            $this->subscribe();
            while (($event = $this->client->nextEvent(0.001)) !== null) {
                $events[] = $event;
            }
        } catch (Throwable) {
            // The socket is gone: the screen hears of it now, and subscribes and opens again on the next call.
            $this->lost = true;
            $this->subscribed = false;
            $this->down = true;
            $this->client->close();
        }
        if ($this->lost) {
            $this->lost = false;
            $events[] = ['event' => self::CONNECTION_LOST, 'data' => []];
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
        } catch (ServiceError) {
            $this->subscribed = false;
        } catch (Throwable $problem) {
            // Nothing answers: trying the call itself too would only wait as long again.
            $this->subscribed = false;

            throw $problem;
        }
    }
}
