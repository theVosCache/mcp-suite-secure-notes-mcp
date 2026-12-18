<?php

declare(strict_types=1);

namespace Tests\Support;

use App\SecureNotes\Tui\Backend;

/**
 * A screen's backend on an in-process service: calls go through a RecordingCaller (so a test can read every line),
 * and events are the ones that arrived since the last look.
 */
final class InProcessBackend implements Backend
{
    private int $seen = 0;

    public function __construct(public readonly RecordingCaller $caller) {}

    public function call(string $method, array $params = []): array
    {
        return $this->caller->call($method, $params);
    }

    public function events(): array
    {
        $events = $this->caller->client->events();
        $new = array_slice($events, $this->seen);
        $this->seen = count($events);

        return $new;
    }
}
