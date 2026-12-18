<?php

declare(strict_types=1);

use App\SecureNotes\Actions\Containers\CreateContainer;
use App\SecureNotes\Actions\Containers\OpenContainer;
use App\SecureNotes\Containers\ContainerStore;
use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Handover\RunKey;
use App\SecureNotes\Crypto\Handover\SealedHandover;
use App\SecureNotes\Crypto\Unlock\UnlockCredentials;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Enums\ContainerKind;
use App\SecureNotes\Enums\Protection;
use App\SecureNotes\Exceptions\DecryptionFailed;

beforeEach(function (): void {
    $this->crypto = new CryptoService;
    $this->handover = new SealedHandover($this->crypto);
    $created = app(CreateContainer::class)->execute('Acme', ContainerKind::Project, Protection::Own, password: 'own password');
    $this->config = $created['config'];
    $this->masterKey = (string) app(OpenContainer::class)->execute($this->config, UnlockCredentials::typed('own password'))->masterKey();
});

it('opens a seal only with the run key it was made for', function (): void {
    $run = RunKey::generate($this->crypto);
    $other = RunKey::generate($this->crypto);
    $sealed = $this->handover->seal($this->masterKey, $this->config, $run->publicKey());

    expect($this->handover->open($sealed, $this->config, $run))->toBe($this->masterKey)
        ->and(fn () => $this->handover->open($sealed, $this->config, $other))->toThrow(DecryptionFailed::class)
        ->and($sealed)->not->toContain(base64_encode($this->masterKey));
});

it('opens nothing once the run key is wiped', function (): void {
    $run = RunKey::generate($this->crypto);
    $sealed = $this->handover->seal($this->masterKey, $this->config, $run->publicKey());

    $run->wipe();

    expect($run->isWiped())->toBeTrue()
        ->and($run->open((string) base64_decode($sealed)))->toBeNull()
        ->and(fn () => $this->handover->open($sealed, $this->config, $run))->toThrow(DecryptionFailed::class);
});

it('refuses a seal for another container or an older vault generation', function (): void {
    $run = RunKey::generate($this->crypto);
    $sealed = $this->handover->seal($this->masterKey, $this->config, $run->publicKey());
    $space = app(CreateContainer::class)->execute('Acme', ContainerKind::Space, Protection::None)['config'];
    $newer = $this->config->withProtection($this->config->protection, $this->config->keyring, $this->config->encryption, $this->config->keypair, 2);

    expect(fn () => $this->handover->open($sealed, $space, $run))->toThrow(DecryptionFailed::class)
        ->and(fn () => $this->handover->open($sealed, $newer, $run))->toThrow(DecryptionFailed::class);
});

it('refuses a changed seal and text that is not a seal', function (): void {
    $run = RunKey::generate($this->crypto);
    $blob = (string) base64_decode($this->handover->seal($this->masterKey, $this->config, $run->publicKey()));
    $blob[10] = $blob[10] === 'a' ? 'b' : 'a';

    expect(fn () => $this->handover->open(base64_encode($blob), $this->config, $run))->toThrow(DecryptionFailed::class)
        ->and(fn () => $this->handover->open('not base64 !', $this->config, $run))->toThrow(DecryptionFailed::class);
});

it('never serializes a run key', function (): void {
    expect(fn () => serialize(RunKey::generate($this->crypto)))->toThrow(LogicException::class);
});

it('writes vault files 0600 in 0700 folders', function (): void {
    $session = app(OpenContainer::class)->execute($this->config, UnlockCredentials::typed('own password'));
    $id = ItemId::generate();
    $session->vault()->write($id, 'a note');
    $folder = "{$this->home}/projects/acme/vault.1";

    clearstatcache();
    expect(fileperms("{$folder}/{$id}") & 0777)->toBe(0600)
        ->and(fileperms($folder) & 0777)->toBe(0700)
        ->and(fileperms("{$this->home}/projects/acme/project.json") & 0777)->toBe(0600)
        ->and(app(ContainerStore::class)->find('acme'))->not->toBeNull();
});
