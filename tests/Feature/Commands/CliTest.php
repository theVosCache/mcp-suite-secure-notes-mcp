<?php

declare(strict_types=1);

use Tests\Support\Processes as Tool;

it('makes a keyring, projects and spaces, links them and shows them, through the service', function (): void {
    $made = Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");
    expect($made->getExitCode())->toBe(0)
        ->and($made->getOutput())->toContain('recovery key')->not->toContain('keyring password');

    expect(Tool::cli($this->home, ['project:create', 'Acme'])->getOutput())->toContain('Made project acme')
        ->and(Tool::cli($this->home, ['space:create', 'Team', '--protection=none'])->getOutput())->toContain('Made space team')
        ->and(Tool::cli($this->home, ['project:create', 'Private', '--protection=own'], [], "own password\nown password\n")->getOutput())->toContain('Its recovery key')
        ->and(Tool::cli($this->home, ['project:create', 'Client', '--template=conneqt'])->getOutput())->toContain('Made project client')->toContain('do not exist: conneqt')
        ->and(Tool::cli($this->home, ['link', 'acme', 'team', '--write'])->getOutput())->toContain('Linked team to acme (write)')
        ->and(Tool::cli($this->home, ['link', 'acme', 'team'])->getOutput())->toContain('(read)');

    $status = Tool::cli($this->home, ['status'])->getOutput();
    expect($status)->toContain('Keyring: password')
        ->toContain('project acme: locked')
        ->toContain('project private: locked')
        ->toContain('space team: no password')
        ->and(Tool::cli($this->home, ['lock'])->getOutput())->toContain('Nothing was unlocked');
});

it('refuses a second keyring and differing passwords', function (): void {
    Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");

    expect(Tool::cli($this->home, ['keyring:create'], [], "another one\nanother one\n")->getErrorOutput())->toContain('already is a keyring')
        ->and(Tool::cli($this->home, ['project:create', 'X', '--protection=own'], [], "one password\nother password\n")->getErrorOutput())->toContain('differ');
});

it('changes the keyring password', function (): void {
    Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");

    expect(Tool::cli($this->home, ['keyring:password'], [], "wrong password\nnew password\nnew password\n")->getExitCode())->toBe(1)
        ->and(Tool::cli($this->home, ['keyring:password'], [], "keyring password\nnew password\nnew password\n")->getOutput())->toContain('is changed');
});

it('asks for the keyring password before it seals a new project to the keyring after a restart', function (): void {
    Tool::cli($this->home, ['keyring:create'], [], "keyring password\nkeyring password\n");
    Tool::cli($this->home, ['serve:stop']);
    Tool::waitFor(fn (): bool => ! file_exists(Tool::socket($this->home)), 5.0);

    $wrong = Tool::cli($this->home, ['project:create', 'Acme'], [], "wrong password\n");
    expect($wrong->getExitCode())->not->toBe(0)
        ->and($wrong->getOutput().$wrong->getErrorOutput())->toContain('did not open the keyring');

    $right = Tool::cli($this->home, ['project:create', 'Acme'], [], "keyring password\n");
    expect($right->getExitCode())->toBe(0)
        ->and($right->getOutput())->toContain('Made project acme')->not->toContain('keyring password')
        ->and(Tool::cli($this->home, ['project:create', 'Beta'])->getOutput())->toContain('Made project beta');
});
