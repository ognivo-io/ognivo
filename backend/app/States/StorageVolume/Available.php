<?php

declare(strict_types=1);

namespace App\States\StorageVolume;

/**
 * State representing an available custom storage volume ready for use.
 */
final class Available extends StorageVolumeState
{
    public static string $name = 'available';
}
