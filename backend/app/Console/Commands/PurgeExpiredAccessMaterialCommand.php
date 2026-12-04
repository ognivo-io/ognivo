<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Access\AccessMaterialProvider;
use Illuminate\Console\Command;

/**
 * Artisan command to scrub expired ephemeral guest access material from access_provisions.
 */
final class PurgeExpiredAccessMaterialCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'access:purge-expired';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purge expired ephemeral guest access material';

    /**
     * Execute the console command.
     */
    public function handle(AccessMaterialProvider $provider): int
    {
        $cleared = $provider->purgeExpired();

        $this->info("Purged {$cleared} expired access material record(s).");

        return self::SUCCESS;
    }
}
