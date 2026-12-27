<?php

declare(strict_types=1);

namespace App\DTO\Vm;

use App\Enums\SuspensionSource;
use App\Enums\Vm\VmSuspensionReason;
use App\Support\Cast;

/**
 * Immutable Data Transfer Object for applying an administrative suspension lock to a VM.
 */
final readonly class SuspendVmDTO
{
    public function __construct(
        public VmSuspensionReason $reason,
        public ?string $note,
        public bool $force,
        public SuspensionSource $source,
        public ?int $actorId = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, SuspensionSource $source, ?int $actorId = null): self
    {
        $rawNote = Cast::stringOrNull($data['note'] ?? null);
        $trimmedNote = $rawNote !== null ? trim($rawNote) : null;

        return new self(
            reason: VmSuspensionReason::from(Cast::string($data['reason'] ?? '')),
            note: $trimmedNote !== '' ? $trimmedNote : null,
            force: Cast::bool($data['force'] ?? false),
            source: $source,
            actorId: $actorId,
        );
    }
}
