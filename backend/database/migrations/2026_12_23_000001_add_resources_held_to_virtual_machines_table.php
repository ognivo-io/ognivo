<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->boolean('resources_held')->default(false)->after('status');
            $table->index(
                ['host_id', 'status', 'resources_held'],
                'virtual_machines_host_status_resources_held_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->dropIndex('virtual_machines_host_status_resources_held_index');
            $table->dropColumn('resources_held');
        });
    }
};
