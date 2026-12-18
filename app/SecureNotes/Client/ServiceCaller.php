<?php

declare(strict_types=1);

namespace App\SecureNotes\Client;

use TheVosCache\McpSuite\Service\Client\ServiceClient;

final readonly class ServiceCaller implements Caller
{
    public function __construct(public ServiceClient $client) {}

    public function call(string $method, array $params = []): array
    {
        return $this->client->call($method, $params);
    }
}
