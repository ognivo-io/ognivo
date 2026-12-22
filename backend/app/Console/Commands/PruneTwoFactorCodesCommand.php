<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TwoFactorEmailCode;
use App\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Prunes expired, consumed, or invalidated two-factor email verification codes older than 24 hours.
 */
final class PruneTwoFactorCodesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'auth:prune-two-factor-codes {--chunk=500 : Maximum rows deleted per batch}';

    /**
     * @var string
     */
    protected $description = 'Prune expired, consumed, or invalidated 2FA email codes older than 24 hours';

    public function handle(): int
    {
        $chunkSize = max(100, min(5000, Cast::int($this->option('chunk'), 500)));
        $cutoff = Carbon::now()->subHours(24);
        $totalDeleted = 0;

        do {
            $ids = TwoFactorEmailCode::query()
                ->where(function (Builder $query) use ($cutoff): void {
                    $query->where('expires_at', '<', $cutoff)
                        ->orWhere(function (Builder $sub) use ($cutoff): void {
                            $sub->whereNotNull('consumed_at')->where('consumed_at', '<', $cutoff);
                        })
                        ->orWhere(function (Builder $sub) use ($cutoff): void {
                            $sub->whereNotNull('invalidated_at')->where('invalidated_at', '<', $cutoff);
                        });
                })
                ->limit($chunkSize)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            /** @var int $deleted */
            $deleted = TwoFactorEmailCode::query()->whereIn('id', $ids)->delete();
            $totalDeleted += $deleted;
        } while ($deleted === $chunkSize);

        $this->info(sprintf('Pruned %d expired/consumed 2FA email code record(s).', $totalDeleted));

        return self::SUCCESS;
    }
}
