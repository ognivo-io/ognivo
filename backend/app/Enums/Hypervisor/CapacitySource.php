<?php

declare(strict_types=1);

namespace App\Enums\Hypervisor;

enum CapacitySource: string
{
    case Manual = 'manual';
    case Discovered = 'discovered';
    case Unknown = 'unknown';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function fromTolerant(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::Unknown;
        }

        return self::tryFrom($value) ?? self::Unknown;
    }

    public function isManual(): bool
    {
        return $this === self::Manual;
    }

    public function isDiscovered(): bool
    {
        return $this === self::Discovered;
    }

    public function isUnknown(): bool
    {
        return $this === self::Unknown;
    }

    public function isKnown(): bool
    {
        return $this !== self::Unknown;
    }
}
