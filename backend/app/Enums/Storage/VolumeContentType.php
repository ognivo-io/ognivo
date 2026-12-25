<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Custom storage volume content type supported by Incus/LXD.
 */
enum VolumeContentType: string
{
    case Block = 'block';
    case Filesystem = 'filesystem';

    /**
     * Whether volumes of this content type require a guest mount path when attached.
     */
    public function requiresMountPath(): bool
    {
        return $this === self::Filesystem;
    }

    /**
     * Whether volumes of this content type can be attached to LXC containers.
     */
    public function supportsContainer(): bool
    {
        return $this === self::Filesystem;
    }
}
