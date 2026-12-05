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
            $table->string('access_method', 16)->default('none')->after('cloud_init');
            $table->string('access_status', 24)->nullable()->after('access_method');
            $table->json('access_progress')->nullable()->after('access_status');
            $table->timestamp('access_applied_at')->nullable()->after('access_progress');
            $table->string('access_error', 64)->nullable()->after('access_applied_at');
            $table->string('default_user', 64)->nullable()->after('access_error');
            $table->unsignedInteger('credential_revision')->default(1)->after('default_user');
            $table->json('access_warnings')->nullable()->after('credential_revision');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->dropColumn([
                'access_method',
                'access_status',
                'access_progress',
                'access_applied_at',
                'access_error',
                'default_user',
                'credential_revision',
                'access_warnings',
            ]);
        });
    }
};
