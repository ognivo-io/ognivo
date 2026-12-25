<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Host;
use App\Services\Storage\VolumeReconciliationService;
use Illuminate\Console\Command;

/**
 * Artisan command to reconcile custom storage volumes and VM attachments against hypervisor hosts.
 */
final class SyncStorageVolumesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'volumes:sync {host? : Optional host ID or name to reconcile}';

    /**
     * @var string
     */
    protected $description = 'Reconcile custom storage volumes and attachments between the database and hypervisor hosts';

    public function __construct(
        private readonly VolumeReconciliationService $reconciliationService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawHost = $this->argument('host');
        $hostArg = is_string($rawHost) ? trim($rawHost) : '';
        $targetHost = null;

        if ($hostArg !== '') {
            $targetHost = Host::query()
                ->where('id', $hostArg)
                ->orWhere('name', $hostArg)
                ->first();

            if ($targetHost === null) {
                $this->error(sprintf('Host [%s] not found.', $hostArg));

                return self::FAILURE;
            }
        }

        $stats = $this->reconciliationService->reconcile($targetHost);

        $this->info(sprintf(
            'Volume reconciliation completed. Hosts checked: %d, Drifts detected: %d, Drifts resolved: %d.',
            $stats['hosts_checked'],
            $stats['drifts_detected'],
            $stats['drifts_resolved'],
        ));

        return self::SUCCESS;
    }
}
