<?php

declare(strict_types=1);

use App\SecureNotes\Crypto\CryptoService;
use App\SecureNotes\Data\KdfParams;
use App\SecureNotes\Exceptions\DecryptionFailed;

beforeEach(function () {
    $this->crypto = new CryptoService;
});

it('encrypts and decrypts with the same key', function () {
    $key = $this->crypto->randomKey();

    $blob = $this->crypto->encrypt('secret note', $key, 'item-1');

    expect($blob)->not->toContain('secret note')
        ->and($this->crypto->decrypt($blob, $key, 'item-1'))->toBe('secret note');
});

it('rejects the wrong key, wrong associated data and tampered data', function () {
    $key = $this->crypto->randomKey();
    $blob = $this->crypto->encrypt('secret note', $key, 'item-1');

    expect(fn () => $this->crypto->decrypt($blob, $this->crypto->randomKey(), 'item-1'))->toThrow(DecryptionFailed::class)
        ->and(fn () => $this->crypto->decrypt($blob, $key, 'item-2'))->toThrow(DecryptionFailed::class)
        ->and(fn () => $this->crypto->decrypt(substr($blob, 0, -1).chr(ord($blob[-1]) ^ 1), $key, 'item-1'))->toThrow(DecryptionFailed::class)
        ->and(fn () => $this->crypto->decrypt('short', $key))->toThrow(DecryptionFailed::class);
});

it('uses a fresh nonce for every encryption', function () {
    $key = $this->crypto->randomKey();

    expect($this->crypto->encrypt('same', $key))->not->toBe($this->crypto->encrypt('same', $key));
});

it('derives the same wrap key only for the same password and salt', function () {
    $kdf = new KdfParams(1, 8192);
    $salt = $this->crypto->randomSalt();

    $first = $this->crypto->deriveFromPassword('correct horse', $salt, $kdf);

    expect($this->crypto->deriveFromPassword('correct horse', $salt, $kdf))->toBe($first)
        ->and($this->crypto->deriveFromPassword('wrong horse', $salt, $kdf))->not->toBe($first)
        ->and($this->crypto->deriveFromPassword('correct horse', $this->crypto->randomSalt(), $kdf))->not->toBe($first);
});

it('wraps and unwraps the master key, and returns null for a wrong wrap key', function () {
    $master = $this->crypto->randomKey();
    $wrapKey = $this->crypto->randomKey();

    $wrapped = $this->crypto->wrapMasterKey($master, $wrapKey);

    expect($this->crypto->unwrapMasterKey($wrapped, $wrapKey))->toBe($master)
        ->and($this->crypto->unwrapMasterKey($wrapped, $this->crypto->randomKey()))->toBeNull()
        ->and($this->crypto->unwrapMasterKey('not base64!!', $wrapKey))->toBeNull();
});

it('formats and parses recovery keys', function () {
    $recovery = $this->crypto->generateRecoveryKey();

    expect($recovery['display'])->toMatch('/^([A-F0-9]{8}-){7}[A-F0-9]{8}$/')
        ->and($this->crypto->parseRecoveryKey($recovery['display']))->toBe($recovery['raw'])
        ->and($this->crypto->parseRecoveryKey(strtolower(str_replace('-', ' ', $recovery['display']))))->toBe($recovery['raw'])
        ->and($this->crypto->parseRecoveryKey('too short'))->toBeNull()
        ->and($this->crypto->parseRecoveryKey(str_repeat('Z', 64)))->toBeNull();
});

it('derives wrap keys from a hardware secret, separately for password OR key and password AND key', function () {
    $secret = random_bytes(32);
    $passwordKey = $this->crypto->randomKey();

    $alone = $this->crypto->deriveFromHardwareSecret($secret);
    $combined = $this->crypto->deriveCombined($passwordKey, $secret);

    expect(strlen($alone))->toBe(32)
        ->and(strlen($combined))->toBe(32)
        ->and($this->crypto->deriveFromHardwareSecret($secret))->toBe($alone)
        ->and($this->crypto->deriveFromHardwareSecret(random_bytes(32)))->not->toBe($alone)
        ->and($this->crypto->deriveCombined($passwordKey, $secret))->toBe($combined)
        ->and($this->crypto->deriveCombined($this->crypto->randomKey(), $secret))->not->toBe($combined)
        ->and($this->crypto->deriveCombined($passwordKey, random_bytes(32)))->not->toBe($combined)
        ->and($combined)->not->toBe($alone);
});
