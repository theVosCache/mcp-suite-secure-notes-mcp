<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Keyring;

use App\SecureNotes\Containers\ContainerPaths;
use App\SecureNotes\Data\KeyringConfig;
use App\SecureNotes\Exceptions\KeyringUnavailable;
use TheVosCache\McpSuite\Common\Support\AtomicFile;
use Throwable;

/**
 * keyring.json: one keyring per securenotes home. The service reads and writes the file. A client (a TUI or the CLI)
 * works on a copy it got from the service, held in memory (inMemory()), and sends the result back: so the unchanged
 * keyring actions run in the client's process, with the password and the keys never leaving it.
 */
final class KeyringStore
{
    private bool $inMemory = false;

    private ?KeyringConfig $memory = null;

    public function __construct(private readonly ContainerPaths $paths) {}

    /**
     * A store that holds one keyring in memory and never touches the file; null: no keyring yet.
     */
    public static function inMemory(ContainerPaths $paths, ?KeyringConfig $keyring): self
    {
        $store = new self($paths);
        $store->inMemory = true;
        $store->memory = $keyring;

        return $store;
    }

    public function exists(): bool
    {
        return $this->inMemory ? $this->memory instanceof KeyringConfig : is_file($this->paths->keyring());
    }

    /**
     * @throws KeyringUnavailable when there is none or it cannot be read
     */
    public function get(): KeyringConfig
    {
        if (! $this->exists()) {
            throw KeyringUnavailable::missing();
        }

        if ($this->inMemory) {
            return $this->memory ?? throw KeyringUnavailable::missing();
        }

        try {
            $data = json_decode((string) file_get_contents($this->paths->keyring()), true, 512, JSON_THROW_ON_ERROR);

            return KeyringConfig::fromArray((array) $data);
        } catch (Throwable) {
            throw KeyringUnavailable::damaged();
        }
    }

    public function save(KeyringConfig $keyring): void
    {
        if ($this->inMemory) {
            $this->memory = $keyring;

            return;
        }

        AtomicFile::write(
            $this->paths->keyring(),
            json_encode($keyring->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL,
        );
    }
}
