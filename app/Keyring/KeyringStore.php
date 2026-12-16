<?php

declare(strict_types=1);

namespace App\Keyring;

use App\Containers\ContainerPaths;
use App\Data\KeyringConfig;
use App\Exceptions\KeyringUnavailable;
use TheVosCache\McpSuite\Common\Support\AtomicFile;
use Throwable;

/**
 * keyring.json: one keyring per securenotes home.
 */
final readonly class KeyringStore
{
    public function __construct(private ContainerPaths $paths) {}

    public function exists(): bool
    {
        return is_file($this->paths->keyring());
    }

    /**
     * @throws KeyringUnavailable when there is none or it cannot be read
     */
    public function get(): KeyringConfig
    {
        if (! $this->exists()) {
            throw KeyringUnavailable::missing();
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
        AtomicFile::write(
            $this->paths->keyring(),
            json_encode($keyring->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL,
        );
    }
}
