<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * File retrieved from or written to a guest instance filesystem.
 */
final readonly class GuestFile
{
    public function __construct(
        public string $content,
        public int $uid = 0,
        public int $gid = 0,
        public string $mode = '0600',
    ) {}
}
