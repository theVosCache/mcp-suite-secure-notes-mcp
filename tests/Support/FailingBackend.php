<?php

declare(strict_types=1);

namespace Tests\Support;

use App\SecureNotes\Tui\Backend;
use TheVosCache\McpSuite\Service\Server\ServiceError;

/**
 * A screen's backend whose service answers one method with an error, for as long as `fails` names it.
 */
final class FailingBackend implements Backend
{
    public ?string $fails = null;

    /** How often the failing method was called. */
    public int $failed = 0;

    public function __construct(private readonly Backend $backend) {}

    public function call(string $method, array $params = []): array
    {
        if ($method === $this->fails) {
            $this->failed++;

            throw ServiceError::refused("No {$method} today.");
        }

        return $this->backend->call($method, $params);
    }

    public function events(): array
    {
        return $this->backend->events();
    }
}
