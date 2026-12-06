<?php

declare(strict_types=1);

namespace App\Support\Network;

/**
 * Generates Locally Administered Unicast MAC addresses (OUI prefix 02:54).
 */
final readonly class MacAddressGenerator
{
    public function generate(): string
    {
        return sprintf(
            '02:54:%02x:%02x:%02x:%02x',
            random_int(0, 255),
            random_int(0, 255),
            random_int(0, 255),
            random_int(0, 255),
        );
    }
}
