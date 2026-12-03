<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('ip_allocations', 'ip_version')) {
            Schema::table('ip_allocations', function (Blueprint $table): void {
                $table->unsignedTinyInteger('ip_version')->default(4)->after('ip_string');
            });
        }

        DB::statement(
            'UPDATE ip_allocations SET ip_version = COALESCE((SELECT ip_version FROM ip_pools WHERE ip_pools.id = ip_allocations.pool_id), 4)'
        );

        $duplicates = DB::table('ip_allocations')
            ->select('virtual_machine_id', 'ip_version')
            ->whereNotNull('virtual_machine_id')
            ->groupBy('virtual_machine_id', 'ip_version')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $vmIds = $duplicates
                ->pluck('virtual_machine_id')
                ->unique()
                ->sort()
                ->values()
                ->implode(', ');

            throw new RuntimeException(
                sprintf(
                    'Cannot create unique index uk_ip_alloc_vm_family: duplicate ip_allocations exist for virtual_machine_id(s): %s.',
                    $vmIds
                )
            );
        }

        $addNonUniqueIndex = ! Schema::hasIndex('ip_allocations', 'idx_ip_alloc_vm_family');
        $addUniqueIndex = ! Schema::hasIndex('ip_allocations', 'uk_ip_alloc_vm_family');

        if ($addNonUniqueIndex || $addUniqueIndex) {
            Schema::table('ip_allocations', function (Blueprint $table) use ($addNonUniqueIndex, $addUniqueIndex): void {
                if ($addNonUniqueIndex) {
                    $table->index(['virtual_machine_id', 'ip_version'], 'idx_ip_alloc_vm_family');
                }

                if ($addUniqueIndex) {
                    $table->unique(['virtual_machine_id', 'ip_version'], 'uk_ip_alloc_vm_family');
                }
            });
        }

        $addIpv6NetworkStatus = ! Schema::hasColumn('virtual_machines', 'ipv6_network_status');
        $addIpv6WaitStartedAt = ! Schema::hasColumn('virtual_machines', 'ipv6_network_wait_started_at');

        if ($addIpv6NetworkStatus || $addIpv6WaitStartedAt) {
            Schema::table('virtual_machines', function (Blueprint $table) use ($addIpv6NetworkStatus, $addIpv6WaitStartedAt): void {
                if ($addIpv6NetworkStatus) {
                    $table->string('ipv6_network_status', 32)
                        ->nullable()
                        ->default(null)
                        ->after('network_wait_started_at');
                }

                if ($addIpv6WaitStartedAt) {
                    $table->timestamp('ipv6_network_wait_started_at')
                        ->nullable()
                        ->default(null)
                        ->after('ipv6_network_status');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $vmColumnsToDrop = array_values(array_filter(
            ['ipv6_network_status', 'ipv6_network_wait_started_at'],
            static fn (string $column): bool => Schema::hasColumn('virtual_machines', $column)
        ));

        if ($vmColumnsToDrop !== []) {
            Schema::table('virtual_machines', function (Blueprint $table) use ($vmColumnsToDrop): void {
                $table->dropColumn($vmColumnsToDrop);
            });
        }

        if (Schema::hasIndex('ip_allocations', 'uk_ip_alloc_vm_family')) {
            Schema::table('ip_allocations', function (Blueprint $table): void {
                $table->dropUnique('uk_ip_alloc_vm_family');
            });
        }

        if (Schema::hasIndex('ip_allocations', 'idx_ip_alloc_vm_family')) {
            Schema::table('ip_allocations', function (Blueprint $table): void {
                $table->dropIndex('idx_ip_alloc_vm_family');
            });
        }

        if (Schema::hasColumn('ip_allocations', 'ip_version')) {
            Schema::table('ip_allocations', function (Blueprint $table): void {
                $table->dropColumn('ip_version');
            });
        }
    }
};
