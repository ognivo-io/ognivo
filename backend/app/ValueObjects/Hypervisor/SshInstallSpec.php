<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Immutable specification for installing, enabling, and verifying an OpenSSH server inside a guest OS.
 */
final readonly class SshInstallSpec
{
    /**
     * @param  list<string>  $packages
     * @param  list<string>  $installCommands
     * @param  list<string>  $enableStartCommands
     * @param  list<string>  $cloudInitRuncmd
     */
    public function __construct(
        public array $packages,
        public array $installCommands,
        public array $enableStartCommands,
        public string $verifyCommand,
        public array $cloudInitRuncmd,
    ) {}
}
