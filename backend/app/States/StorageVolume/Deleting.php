<?php

declare(strict_types=1);

namespace App\States\StorageVolume;

/**
 * State representing a custom storage volume currently being deleted.
 */
final class Deleting extends StorageVolumeState
{
    public static string $name = 'deleting';
}
