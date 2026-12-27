<?php

declare(strict_types=1);

namespace App\SecureNotes\Support;

use App\SecureNotes\Data\ContainerConfig;
use App\SecureNotes\Notes\LinkedSpace;

/**
 * The linked space a call means. Every space has a slug of its own, so that decides; a name counts only when no slug
 * matches, because a space can be renamed to what another one's slug is.
 */
final class PickSpace
{
    /**
     * @template T of ContainerConfig|LinkedSpace
     *
     * @param  array<array-key, T>  $spaces
     * @return T|null
     */
    public static function from(array $spaces, string $slugOrName): ContainerConfig|LinkedSpace|null
    {
        $wanted = trim($slugOrName);
        foreach ($spaces as $space) {
            if ($space->slug === $wanted) {
                return $space;
            }
        }
        foreach ($spaces as $space) {
            if (strcasecmp($space->name, $wanted) === 0) {
                return $space;
            }
        }

        return null;
    }
}
