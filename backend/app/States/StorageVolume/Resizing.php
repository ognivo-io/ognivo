<?php

declare(strict_types=1);

namespace App\States\StorageVolume;

/**
 * State representing a custom storage volume currently being resized.
 */
final class Resizing extends StorageVolumeState
{
    public static string $name = 'resizing';
}
