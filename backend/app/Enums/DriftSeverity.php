<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Severity classification for hypervisor-to-database drift reports.
 */
enum DriftSeverity: string
{
    case Critical = 'critical';
    case Warning = 'warning';
    case Info = 'info';

    /**
     * Classify a drift report kind into its operational severity tier.
     */
    public static function forKind(string $kind): self
    {
        return match ($kind) {
            'orphan_instance', 'cleanup_failed', 'missing_in_db', 'orphan_volume', 'volume_missing_on_host' => self::Critical,
            'resource_mismatch', 'missing_on_host', 'pool_mismatch', 'volume_missing_in_db', 'volume_attachment_mismatch' => self::Warning,
            'state_mismatch' => self::Info,
            default => self::Warning,
        };
    }

    /**
     * Return all drift kinds that belong to the given severity tier.
     *
     * @return list<string>
     */
    public static function kindsForSeverity(self $severity): array
    {
        return match ($severity) {
            self::Critical => ['orphan_instance', 'cleanup_failed', 'missing_in_db', 'orphan_volume', 'volume_missing_on_host'],
            self::Warning => ['resource_mismatch', 'missing_on_host', 'pool_mismatch', 'volume_missing_in_db', 'volume_attachment_mismatch'],
            self::Info => ['state_mismatch'],
        };
    }
}
