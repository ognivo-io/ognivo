<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\IdempotencyKey;
use App\Support\Cast;
use Illuminate\Console\Command;

/**
 * Artisan command to prune expired idempotency key records in bounded chunks.
 */
final class PruneIdempotencyKeysCommand extends Command
{
    private const int CHUNK_SIZE = 1000;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'idempotency:prune';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete expired idempotency key records';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $cutoff = now();
        $totalDeleted = 0;

        do {
            $ids = IdempotencyKey::query()
                ->where('expires_at', '<=', $cutoff)
                ->limit(self::CHUNK_SIZE)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            /** @var list<int> $idList */
            $idList = $ids->map(static fn (mixed $id): int => Cast::int($id))->values()->all();
            $deleted = Cast::int(IdempotencyKey::query()->whereIn('id', $idList)->delete());
            $totalDeleted += $deleted;
        } while ($ids->count() === self::CHUNK_SIZE && $deleted > 0);

        $this->info("Pruned {$totalDeleted} expired idempotency key record(s).");

        return self::SUCCESS;
    }
}
