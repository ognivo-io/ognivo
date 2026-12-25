<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drift_reports', function (Blueprint $table): void {
            $table->foreignId('storage_volume_id')
                ->nullable()
                ->after('virtual_machine_id')
                ->constrained('storage_volumes')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('drift_reports', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('storage_volume_id');
        });
    }
};
