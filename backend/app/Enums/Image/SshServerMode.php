<?php

declare(strict_types=1);

namespace App\Enums\Image;

/**
 * Mode describing SSH server availability and provisioning requirement for an image profile.
 */
enum SshServerMode: string
{
    case Present = 'present';
    case Install = 'install';
    case Absent = 'absent';
}
