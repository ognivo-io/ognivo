<?php

declare(strict_types=1);

namespace App\Enums\Image;

/**
 * Origin of capability metadata for an image type profile.
 */
enum CapabilitiesSource: string
{
    case Declared = 'declared';
    case Discovered = 'discovered';
    case Probed = 'probed';
    case Unknown = 'unknown';
}
