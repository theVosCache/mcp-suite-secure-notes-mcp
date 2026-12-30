<?php

declare(strict_types=1);

use App\SecureNotes\Server\SecureNotesService;
use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Service\Client\ServiceClient;
use TheVosCache\McpSuite\Service\Client\Starter;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\Testing\Render;

it('hides what it showed before it tries to reach the service again', function (string $before): void {
    $service = Tool::serve($this->home);
    Tool::cli($this->home, ['project:create', 'Acme', '--protection=own'], [], "own password 1\nown password 1\n");
    // Like a tool that was removed: nothing can start the service again, and trying takes a while.
    $tries = 0;
    $starter = new class(function () use (&$tries): void {
        $tries++;
    }) implements Starter
    {
        public function __construct(private readonly Closure $try) {}

        public function start(): void
        {
            ($this->try)();
        }
    };
    $client = new ServiceClient(Tool::socket($this->home), ['client' => 'viewer', 'name' => 'test'], SecureNotesService::API, $starter, 'securenotes', 0.2);
    $data = new ViewerData(new ApiBackend($client), 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work());
    openScreen($viewer, 'own password 1');
    $data->act('notes.create', ['title' => 'Secret plan', 'summary' => 'x', 'body' => 'y']);
    $viewer->tick();
    expect(Render::text($viewer->build()))->not->toContain('is locked')->and($data->index)->not->toBe([]);
    if ($before === 'a load was asked for') {
        $data->reload();
    }
    if ($before === 'a linked space was just locked') {
        $data->opened['spaces'] = [['slug' => 'team', 'name' => 'Team', 'mode' => 'read', 'locked' => false, 'config' => ['protection' => 'own']]];
        (fn () => $this->onEvents([['event' => 'lock.changed', 'data' => ['kind' => 'space', 'slug' => 'team', 'locked' => true, 'why' => 'idle']]]))->call($data);
        $viewer->tick(); // draws that, and rests a moment before it loads
        expect($data->index)->not->toBe([]);
    }
    if ($before === 'the last load failed') {
        (function (): void {
            $this->dirty = true;
            $this->problem = 'It failed.';
        })->call($data);
    }

    $service->signal(SIGTERM);
    $service->wait();
    Tool::waitFor(function () use ($viewer, $data): bool {
        $viewer->tick();

        return $data->index === [];
    }, 5.0);

    expect($tries)->toBe(0)
        ->and($data->index)->toBe([])
        ->and($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build()))->toContain('The service stopped or restarted, and wiped every key.');

    // After that it does try again, once per tick, and says when that fails.
    $data->problem = null;
    expect(Tool::waitFor(function () use ($viewer, $data): bool {
        $viewer->tick();

        return $data->problem !== null;
    }, 10.0))->toBeTrue()->and($tries)->toBe(1);
})->with(['nothing was asked', 'a load was asked for', 'a linked space was just locked', 'the last load failed']);

it('hides what it showed and opens the container again when the service restarts under it', function (): void {
    $service = Tool::serve($this->home);
    Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");
    Tool::cli($this->home, ['project:create', 'Acme']);
    $data = new ViewerData(new ApiBackend(Tool::client($this->home, 'viewer')), 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $viewer = ViewerScreen::viewer($data, fn (Closure $work, ?string $notice = null): mixed => $work());
    openScreen($viewer);
    $data->act('notes.create', ['title' => 'Secret plan', 'summary' => 'x', 'body' => 'y']);
    $viewer->tick();
    expect($data->isLocked())->toBeFalse()->and($data->index['project']['notes'])->toHaveCount(1);

    Tool::cli($this->home, ['serve:stop']);
    $service->wait();
    Tool::serve($this->home);
    Tool::waitFor(function () use ($viewer, $data): bool {
        $viewer->tick();

        return $data->isLocked() && $data->problem === null && Tool::client($this->home)->call('container.list')['containers'][0]['tui'];
    }, 5.0);

    expect($data->isLocked())->toBeTrue()
        ->and($data->index)->toBe([])
        ->and($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build()))->toContain('The service stopped or restarted, and wiped every key.')
        ->and(collect(Tool::client($this->home)->call('container.list')['containers'])->firstWhere('slug', 'acme')['tui'])->toBeTrue();
});

it('closes the linked spaces that were unlocked before it reaches the service again', function (array $event): void {
    Tool::serve($this->home);
    Tool::cli($this->home, ['project:create', 'Acme', '--protection=none']);
    $data = new ViewerData(new ApiBackend(Tool::client($this->home, 'viewer')), 'project', 'acme', notifier: new Notifier(fn (string $out) => null));
    $data->open();
    $data->opened['spaces'] = [
        ['slug' => 'team', 'locked' => false, 'config' => ['protection' => 'keyring']],
        ['slug' => 'plain', 'locked' => false, 'config' => ['protection' => 'none']],
    ];

    (fn () => $this->onEvents([$event]))->call($data);

    expect(array_column($data->spaces(), 'locked', 'slug'))->toBe(['team' => true, 'plain' => false]);
})->with([
    'connection lost' => [['event' => ApiBackend::CONNECTION_LOST, 'data' => []]],
    'space locked' => [['event' => 'lock.changed', 'data' => ['kind' => 'space', 'slug' => 'team', 'locked' => true, 'why' => 'stopping']]],
]);
