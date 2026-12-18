<?php

declare(strict_types=1);

namespace App\SecureNotes\Server\Access;

/**
 * The code an unlocked viewer shows at its top right (the viewer code rework, decisions 1 to 3): an AI session that
 * is given it reaches that viewer's container. The service keeps only a keyed hash of it, never the code.
 */
final readonly class ViewerCode
{
    public function __construct(
        public string $id,
        public int $viewer,
        public string $target,
        public string $hash,
        public int $createdAt,
    ) {}
}
