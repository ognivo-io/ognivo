<?php

declare(strict_types=1);

namespace App\Enums\Image;

/**
 * Operating system family classification for catalog images.
 */
enum OsType: string
{
    case Linux = 'linux';
    case Windows = 'windows';
    case Bsd = 'bsd';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function fromTolerant(?string $value): self
    {
        if ($value === null) {
            return self::Other;
        }

        return self::tryFrom($value) ?? self::Other;
    }

    public function isLinux(): bool
    {
        return $this === self::Linux;
    }
}
