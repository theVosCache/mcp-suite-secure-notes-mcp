<?php

declare(strict_types=1);

namespace Tests\Support;

use App\SecureNotes\Client\Caller;
use RuntimeException;
use TheVosCache\McpSuite\Service\Server\ServiceError;
use TheVosCache\McpSuite\Service\Testing\InProcessClient;

/**
 * A Caller on an in-process client that keeps every line it sent and every message it got, so a test can check
 * what crossed the socket.
 */
final class RecordingCaller implements Caller
{
    /** @var list<string> */
    public array $sent = [];

    public function __construct(public readonly InProcessClient $client) {}

    public function call(string $method, array $params = []): array
    {
        $answer = $this->client->answer($this->send($method, $params));
        if ($answer === null) {
            throw new RuntimeException("{$method} has no answer yet.");
        }
        if (isset($answer['error'])) {
            $error = (array) $answer['error'];

            throw new ServiceError((string) $error['code'], (string) $error['message']);
        }

        return (array) $answer['result'];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function send(string $method, array $params = []): int
    {
        $this->sent[] = (string) json_encode(['method' => $method, 'params' => $params]);

        return $this->client->send($method, $params);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function answer(int $id): ?array
    {
        return $this->client->answer($id);
    }

    /**
     * Every line both ways, as one text.
     */
    public function transcript(): string
    {
        $received = (fn (): array => $this->received)->call($this->client);

        return implode("\n", [...$this->sent, ...array_map(fn (array $message): string => (string) json_encode($message), $received)]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(string $name): array
    {
        return array_values(array_filter($this->client->events(), fn (array $event): bool => $event['event'] === $name));
    }
}
