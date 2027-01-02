<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Snapshot\RunScheduledSnapshotsAction;
use Illuminate\Console\Command;

/**
 * Artisan command to dispatch due automatic snapshots for eligible virtual machines.
 */
final class RunScheduledSnapshotsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'snapshots:run-scheduled';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Dispatch scheduled automatic snapshots for eligible virtual machines';

    public function __construct(
        private readonly RunScheduledSnapshotsAction $action,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dispatched = $this->action->handle();
        $this->info(sprintf('Scheduled snapshots dispatched: %d.', $dispatched));

        return self::SUCCESS;
    }
}
