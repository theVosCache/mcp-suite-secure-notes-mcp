<?php

declare(strict_types=1);

namespace App\SecureNotes\Client;

/**
 * Calls the service's API: a real ServiceClient (ServiceCaller), or in tests a recording in-process client.
 */
interface Caller
{
    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = []): array;
}
