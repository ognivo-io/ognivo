<?php

declare(strict_types=1);

namespace App\ValueObjects\Ssh;

/**
 * Validated and normalized representation of an OpenSSH public key.
 */
final readonly class ParsedSshPublicKey
{
    public function __construct(
        public string $type,
        public string $publicKey,
        public string $fingerprint,
        public ?int $bits = null,
    ) {}
}
