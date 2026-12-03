<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CheckIpAllocationFamilyConsistencyCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ipam:check-family-consistency';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify that every ip_allocations.ip_version matches its parent ip_pools.ip_version.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $mismatches = DB::table('ip_allocations')
            ->join('ip_pools', 'ip_allocations.pool_id', '=', 'ip_pools.id')
            ->whereColumn('ip_allocations.ip_version', '!=', 'ip_pools.ip_version')
            ->select([
                'ip_allocations.id',
                'ip_allocations.pool_id',
                'ip_allocations.ip_version as alloc_version',
                'ip_pools.ip_version as pool_version',
            ])
            ->orderBy('ip_allocations.id')
            ->get();

        if ($mismatches->isEmpty()) {
            $this->info('All IP allocation family values match their parent pools.');

            return self::SUCCESS;
        }

        $this->error(sprintf('Found %d IP allocation family mismatch(es).', $mismatches->count()));

        $rows = [];
        foreach ($mismatches as $row) {
            $rows[] = [
                Cast::int($row->id),
                Cast::int($row->pool_id),
                Cast::int($row->alloc_version),
                Cast::int($row->pool_version),
            ];
        }

        $this->table(
            ['Allocation ID', 'Pool ID', 'Allocation ip_version', 'Pool ip_version'],
            $rows,
        );

        return self::FAILURE;
    }
}
