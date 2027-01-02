<?php

declare(strict_types=1);

namespace App\Enums\Snapshot;

use Illuminate\Support\Carbon;

/**
 * Supported automatic snapshot frequencies for versioned VPS plans.
 */
enum AutoSnapshotFrequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Determine whether an automatic snapshot is due at the given timestamp.
     */
    public function isDue(?Carbon $lastRunAt, Carbon $now): bool
    {
        if ($lastRunAt === null) {
            return true;
        }

        return $this->nextTheoreticalRunAt($lastRunAt)->lte($now);
    }

    /**
     * Compute the next scheduled run timestamp for display and scheduling.
     */
    public function nextRunAt(?Carbon $lastRunAt, Carbon $now): Carbon
    {
        if ($lastRunAt === null) {
            return $now->copy();
        }

        $candidate = $this->nextTheoreticalRunAt($lastRunAt);

        if ($candidate->lte($now)) {
            return $now->copy();
        }

        return $candidate;
    }

    private function nextTheoreticalRunAt(Carbon $lastRunAt): Carbon
    {
        return match ($this) {
            self::Daily => $lastRunAt->copy()->addDay(),
            self::Weekly => $lastRunAt->copy()->addWeek(),
        };
    }
}
