<?php

declare(strict_types=1);

namespace App\SecureNotes\Crypto\Vault;

use Illuminate\Support\Facades\File;

/**
 * What the plain and the encrypted vault share: one file per item in a folder, named by the item id.
 * The class needs a private string $directory.
 */
trait StoresItemFiles
{
    public function delete(string $id): void
    {
        ItemId::assertValid($id);

        $path = $this->path($id);
        if (is_file($path)) {
            File::delete($path);
        }
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        if (! is_dir($this->directory)) {
            return [];
        }

        $ids = array_values(array_filter(
            scandir($this->directory) ?: [],
            ItemId::isValid(...),
        ));
        sort($ids);

        return $ids;
    }

    /**
     * Changes whenever an item is added, removed or rewritten, even by another process. Cheap: it only looks
     * at file names, sizes and modification times, and never at content.
     */
    public function version(): string
    {
        clearstatcache();
        $parts = [];
        foreach ($this->ids() as $id) {
            $stat = @stat($this->path($id));
            // Files are replaced by renaming a new one into place, so the inode changes with every write, also within a second.
            $parts[] = $id.':'.($stat === false ? 0 : $stat['mtime'].'.'.$stat['size'].'.'.$stat['ino']);
        }

        return md5(implode('|', $parts));
    }

    private function path(string $id): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$id;
    }
}
