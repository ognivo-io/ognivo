<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Result of a non-interactive command execution inside a guest instance.
 */
final readonly class ExecResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $timedOut = false,
    ) {}
}
