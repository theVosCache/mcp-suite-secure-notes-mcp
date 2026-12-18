<?php

declare(strict_types=1);

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Crypto\Vault\EncryptedVault;
use App\SecureNotes\Crypto\Vault\ItemId;
use App\SecureNotes\Crypto\Vault\PlainVault;
use App\SecureNotes\Exceptions\DecryptionFailed;

beforeEach(function () {
    $this->directory = useTemporaryHome().'/vault';
    mkdir($this->directory, 0700, true);
    $this->crypto = new CryptoService;
});

it('stores, lists and deletes plain items', function () {
    $vault = new PlainVault($this->directory);
    $id = ItemId::generate();

    $vault->write($id, 'hello');

    expect($vault->read($id))->toBe('hello')
        ->and($vault->ids())->toBe([$id])
        ->and(file_get_contents($this->directory.'/'.$id))->toBe('hello');

    $vault->delete($id);

    expect($vault->read($id))->toBeNull()->and($vault->ids())->toBe([]);
});

it('encrypts items on disk and decrypts them on read', function () {
    $vault = new EncryptedVault($this->directory, $this->crypto->randomKey(), $this->crypto);
    $id = ItemId::generate();

    $vault->write($id, 'top secret body');

    expect($vault->read($id))->toBe('top secret body')
        ->and(file_get_contents($this->directory.'/'.$id))->not->toContain('top secret body')
        ->and(file_get_contents($this->directory.'/'.$id))->toStartWith('SNV1');
});

it('cannot read an encrypted vault with another key', function () {
    $id = ItemId::generate();
    (new EncryptedVault($this->directory, $this->crypto->randomKey(), $this->crypto))->write($id, 'secret');

    $other = new EncryptedVault($this->directory, $this->crypto->randomKey(), $this->crypto);

    expect(fn () => $other->read($id))->toThrow(DecryptionFailed::class);
});

it('detects a file that was copied under another id', function () {
    $vault = new EncryptedVault($this->directory, $this->crypto->randomKey(), $this->crypto);
    $first = ItemId::generate();
    $second = ItemId::generate();
    $vault->write($first, 'first');
    copy($this->directory.'/'.$first, $this->directory.'/'.$second);

    expect(fn () => $vault->read($second))->toThrow(DecryptionFailed::class);
});

it('rejects ids that could escape the vault directory', function () {
    $vault = new PlainVault($this->directory);

    expect(fn () => $vault->write('../evil', 'x'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $vault->read('not-an-id'))->toThrow(InvalidArgumentException::class);
});

it('does not list temporary or foreign files', function () {
    $vault = new PlainVault($this->directory);
    $id = ItemId::generate();
    $vault->write($id, 'x');
    file_put_contents($this->directory.'/'.$id.'.abcd.tmp', 'partial');
    file_put_contents($this->directory.'/notes.txt', 'foreign');

    expect($vault->ids())->toBe([$id]);
});

it('sees a change in the version even when the new content has the same size within the same second', function () {
    $vault = new PlainVault($this->directory);
    $id = ItemId::generate();

    $vault->write($id, 'aaaa');
    $before = $vault->version();
    $vault->write($id, 'bbbb');

    expect($vault->version())->not->toBe($before);
});
