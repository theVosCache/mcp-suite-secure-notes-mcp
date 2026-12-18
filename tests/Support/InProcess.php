<?php

declare(strict_types=1);

namespace Tests\Support;

use App\SecureNotes\Server\SecureNotesService;
use App\SecureNotes\Server\ServiceState;
use TheVosCache\McpSuite\Service\Server\ManualTimers;
use TheVosCache\McpSuite\Service\Server\Service;
use TheVosCache\McpSuite\Service\Server\ServiceDefinition;
use TheVosCache\McpSuite\Service\Testing\InProcessClient;

/**
 * The real service definition in the test's process, with manual timers and a clock the test moves.
 */
final class InProcess
{
    public Service $service;

    public ManualTimers $timers;

    public int $now = 1_800_000_000;

    public function __construct()
    {
        $this->timers = new ManualTimers;
        $this->service = new Service(app(ServiceDefinition::class), $this->timers);
        app(ServiceState::class)->now = fn (): int => $this->now;
        $this->service->start();
    }

    public function client(string $kind, string $name = 'test'): RecordingCaller
    {
        $client = new InProcessClient($this->service);
        $caller = new RecordingCaller($client);
        $caller->call('hello', ['api' => SecureNotesService::API, 'client' => $kind, 'name' => $name]);
        $caller->call('subscribe', ['events' => ['*']]);

        return $caller;
    }

    public function state(): ServiceState
    {
        return app(ServiceState::class);
    }

    public function stop(): void
    {
        $this->service->definition()->stopping($this->service);
    }
}
