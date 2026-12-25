<?php

declare(strict_types=1);

namespace App\Enums\Storage;

/**
 * Operational status of a discovered storage pool.
 */
enum StoragePoolStatus: string
{
    case Created = 'created';
    case Pending = 'pending';
    case Missing = 'missing';
    case Error = 'error';

    /**
     * Map an Incus/LXD pool status string into the internal status enum.
     */
    public static function fromIncus(?string $status): self
    {
        return match (strtolower(trim($status ?? ''))) {
            'created' => self::Created,
            'pending' => self::Pending,
            default => self::Error,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isHealthy(): bool
    {
        return $this === self::Created;
    }
}
