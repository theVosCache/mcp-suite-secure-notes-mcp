<?php

declare(strict_types=1);

it('declares strict types in every PHP file', function (): void {
    $root = dirname(__DIR__, 2);
    $missing = [];
    foreach (['app', 'bootstrap', 'config', 'tests'] as $folder) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if (! str_contains((string) file_get_contents($file->getPathname()), 'declare(strict_types=1);')) {
                $missing[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
    }

    expect($missing)->toBe([]);
});
