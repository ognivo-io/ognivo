<?php

declare(strict_types=1);

namespace App\ValueObjects\Hypervisor;

/**
 * Immutable outcome of a read-only hypervisor instance existence probe.
 *
 * Strictly distinguishes a verified Incus/LXD JSON 404 from unreachable hosts
 * and non-404 HTTP/proxy errors so drift re-checks never release resources on
 * ambiguous failures.
 */
final readonly class InstanceProbeResult
{
    public const string STATE_FOUND = 'found';

    public const string STATE_NOT_FOUND = 'not_found';

    public const string STATE_UNREACHABLE = 'unreachable';

    public const string STATE_ERROR = 'error';

    private function __construct(
        public string $state,
        public ?string $status = null,
        public ?string $error = null,
        public ?int $httpStatus = null,
    ) {}

    public static function found(string $status): self
    {
        return new self(
            state: self::STATE_FOUND,
            status: $status,
        );
    }

    public static function notFound(): self
    {
        return new self(
            state: self::STATE_NOT_FOUND,
            httpStatus: 404,
        );
    }

    public static function unreachable(string $error): self
    {
        return new self(
            state: self::STATE_UNREACHABLE,
            error: $error,
        );
    }

    public static function error(string $error, ?int $httpStatus = null): self
    {
        return new self(
            state: self::STATE_ERROR,
            error: $error,
            httpStatus: $httpStatus,
        );
    }

    public function isFound(): bool
    {
        return $this->state === self::STATE_FOUND;
    }

    public function isNotFound(): bool
    {
        return $this->state === self::STATE_NOT_FOUND;
    }

    public function isUnreachable(): bool
    {
        return $this->state === self::STATE_UNREACHABLE;
    }

    public function isError(): bool
    {
        return $this->state === self::STATE_ERROR;
    }
}
