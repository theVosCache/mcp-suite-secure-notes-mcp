<?php

declare(strict_types=1);

use TheVosCache\McpSuite\Common\Home\HomeFolder;
use TheVosCache\McpSuite\Common\Tool;

it('is the securenotes tool, with its settings under SECURENOTES_', function (): void {
    $tool = app(Tool::class);

    expect($tool->name)->toBe('securenotes')
        ->and($tool->env('HOME'))->toBe('SECURENOTES_HOME')
        ->and($tool->repository)->toBe('theVosCache/mcp-suite-secure-notes-mcp')
        ->and($tool->asset)->toBe('securenotes');
});

it('runs every test in a temporary home and leaves the real one alone', function (): void {
    $real = getenv('HOME').'/.securenotes';
    $realExisted = file_exists($real);
    $realModified = $realExisted ? filemtime($real) : null;

    $home = app(HomeFolder::class);
    $home->ensure();
    file_put_contents($home->in('probe.txt'), 'x');

    clearstatcache();
    expect($home->path)->toBe($this->home)
        ->and(str_starts_with($home->path, (string) getenv('HOME')))->toBeFalse()
        ->and(is_file($home->in('probe.txt')))->toBeTrue()
        ->and(file_exists($real))->toBe($realExisted)
        ->and($realExisted ? filemtime($real) : null)->toBe($realModified);
});

it('refuses HTTP requests that no test faked', function (): void {
    expect(fn () => Http::get('https://example.com'))->toThrow(RuntimeException::class);
});

it('uses a cheap Argon2id in tests and libsodium\'s moderate cost otherwise', function (): void {
    expect(config('securenotes.kdf'))->toBe(['ops' => 1, 'mem' => 8192])
        ->and(SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE)->toBe(3);
});
