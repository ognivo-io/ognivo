<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('host_storage_pools', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('host_id')->constrained('hosts')->cascadeOnDelete();
            $table->string('name', 128);
            $table->string('driver', 32)->default('unknown');
            $table->string('status', 32)->default('created');
            $table->string('usage', 32)->default('instances_and_volumes');
            $table->string('allowed_instance_types', 32)->default('both');
            $table->boolean('is_default')->default(false);
            $table->tinyInteger('default_marker')->nullable();
            $table->boolean('is_active')->default(false);
            $table->boolean('needs_review')->default(false);
            $table->boolean('allow_snapshots')->default(true);
            $table->json('driver_config')->nullable();
            $table->unsignedInteger('total_gb')->default(0);
            $table->unsignedInteger('used_gb')->default(0);
            $table->unsignedInteger('manual_total_gb')->nullable();
            $table->unsignedInteger('disk_reserve_gb')->nullable();
            $table->decimal('disk_overcommit', 4, 2)->default(1.00);
            $table->unsignedTinyInteger('max_physical_usage_percent')->default(85);
            $table->unsignedInteger('max_volume_size_gb')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['host_id', 'name']);
            $table->unique(['host_id', 'default_marker']);
        });

        Schema::table('hosts', function (Blueprint $table): void {
            $table->string('server_version', 64)->nullable()->after('driver');
        });

        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->unsignedBigInteger('host_storage_pool_id')->nullable()->after('host_id');
        });

        $now = now();
        $hosts = DB::table('hosts')->select(['id', 'driver', 'total_storage_gb', 'disk_overcommit', 'capacity_source'])->get();

        foreach ($hosts as $host) {
            $rawTotalStorage = is_numeric($host->total_storage_gb ?? null) ? (int) $host->total_storage_gb : 0;
            $rawOvercommit = is_numeric($host->disk_overcommit ?? null) ? (float) $host->disk_overcommit : 1.00;
            $driver = is_string($host->driver ?? null) && $host->driver === 'fake' ? 'zfs' : 'unknown';
            $capacitySource = is_string($host->capacity_source ?? null) ? $host->capacity_source : 'unknown';
            $manualTotalGb = ($capacitySource === 'manual' && $rawTotalStorage > 0) ? $rawTotalStorage : null;

            $defaultPoolId = DB::table('host_storage_pools')->insertGetId([
                'host_id' => (int) $host->id,
                'name' => 'default',
                'driver' => $driver,
                'status' => 'created',
                'usage' => 'instances_and_volumes',
                'allowed_instance_types' => 'both',
                'is_default' => true,
                'default_marker' => 1,
                'is_active' => true,
                'needs_review' => false,
                'allow_snapshots' => true,
                'disk_overcommit' => max(1.00, min(4.00, $rawOvercommit)),
                'total_gb' => max(0, $rawTotalStorage),
                'used_gb' => 0,
                'manual_total_gb' => $manualTotalGb,
                'max_physical_usage_percent' => 85,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('virtual_machines')
                ->where('host_id', (int) $host->id)
                ->update(['host_storage_pool_id' => $defaultPoolId]);
        }

        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->foreign('host_storage_pool_id')
                ->references('id')
                ->on('host_storage_pools')
                ->nullOnDelete();
            $table->index('host_storage_pool_id');
        });

        Schema::table('hosts', function (Blueprint $table): void {
            $table->dropColumn(['total_storage_gb', 'disk_overcommit']);
        });
    }

    public function down(): void
    {
        Schema::table('hosts', function (Blueprint $table): void {
            $table->unsignedInteger('total_storage_gb')->default(0)->after('total_ram_mb');
            $table->decimal('disk_overcommit', 4, 2)->default(1.00)->after('ram_overcommit');
        });

        $defaultPools = DB::table('host_storage_pools')
            ->where('is_default', true)
            ->select(['host_id', 'total_gb', 'manual_total_gb', 'disk_overcommit'])
            ->get();

        foreach ($defaultPools as $pool) {
            $totalStorage = is_numeric($pool->manual_total_gb ?? null)
                ? (int) $pool->manual_total_gb
                : (is_numeric($pool->total_gb ?? null) ? (int) $pool->total_gb : 0);
            $overcommit = is_numeric($pool->disk_overcommit ?? null) ? (float) $pool->disk_overcommit : 1.00;

            DB::table('hosts')
                ->where('id', (int) $pool->host_id)
                ->update([
                    'total_storage_gb' => $totalStorage,
                    'disk_overcommit' => $overcommit,
                ]);
        }

        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->dropForeign(['host_storage_pool_id']);
            $table->dropIndex(['host_storage_pool_id']);
            $table->dropColumn('host_storage_pool_id');
        });

        Schema::table('hosts', function (Blueprint $table): void {
            $table->dropColumn('server_version');
        });

        Schema::dropIfExists('host_storage_pools');
    }
};
