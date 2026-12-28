<?php

declare(strict_types=1);

use App\SecureNotes\Tui\ApiBackend;
use App\SecureNotes\Tui\Viewer\ViewerData;
use App\SecureNotes\Tui\Viewer\ViewerScreen;
use Tests\Support\Processes as Tool;
use TheVosCache\McpSuite\Tui\Notifier;
use TheVosCache\McpSuite\Tui\Testing\Render;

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

        return $data->isLocked() && $data->opened !== [];
    }, 5.0);

    expect($data->isLocked())->toBeTrue()
        ->and($data->index)->toBe([])
        ->and($viewer->showsLockScreen())->toBeTrue()
        ->and(Render::text($viewer->build()))->toContain('The service stopped or restarted, and wiped every key.')
        ->and(collect(Tool::client($this->home)->call('container.list')['containers'])->firstWhere('slug', 'acme')['tui'])->toBeTrue();
});
