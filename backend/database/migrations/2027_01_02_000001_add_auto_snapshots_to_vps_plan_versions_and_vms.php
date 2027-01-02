<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vps_plan_versions', function (Blueprint $table): void {
            $table->string('auto_snapshot_frequency', 16)->nullable()->after('net_upload_mbps');
            $table->unsignedSmallInteger('auto_snapshot_retention')->nullable()->after('auto_snapshot_frequency');
        });

        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->timestamp('last_auto_snapshot_at')->nullable()->after('vps_plan_version_id');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->dropColumn('last_auto_snapshot_at');
        });

        Schema::table('vps_plan_versions', function (Blueprint $table): void {
            $table->dropColumn([
                'auto_snapshot_frequency',
                'auto_snapshot_retention',
            ]);
        });
    }
};
