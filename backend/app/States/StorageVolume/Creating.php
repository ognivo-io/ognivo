<?php

declare(strict_types=1);

namespace App\States\StorageVolume;

/**
 * State representing a custom storage volume currently being created.
 */
final class Creating extends StorageVolumeState
{
    public static string $name = 'creating';
}
