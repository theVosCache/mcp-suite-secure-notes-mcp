<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;

/**
 * The state of one `securenotes mcp` process, which is one AI session: the client's name, the project or space the
 * session picked (none until target_use), and its connection to the service (started when it is not running). After
 * the service restarts, the pick is sent again on the new connection.
 */
final class McpSession
{
    /** @var array{kind: string, slug: string}|null */
    public ?array $target = null;

    public string $client = 'an AI';

    /** Set when the session's tool list changed; the server tells the client after its answer. */
    public bool $listChanged = false;

    private ?ServiceClient $service = null;

    public function __construct(private readonly ServiceDefinition $definition) {}

    /**
     * Calls the service as an `mcp` client. A call on a locked container may wait up to the unlock wait.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the service cannot be reached
     */
    public function call(string $method, array $params = []): array
    {
        if (! $this->service instanceof ServiceClient) {
            $this->service = $this->definition->client(['client' => 'mcp', 'name' => $this->client]);
            $this->service->onReconnect(function (ServiceClient $client): void {
                if ($this->target !== null) {
                    $client->call('session.use', $this->target);
                }
            });
        }

        return $this->service->call($method, $params, 75.0);
    }
}
