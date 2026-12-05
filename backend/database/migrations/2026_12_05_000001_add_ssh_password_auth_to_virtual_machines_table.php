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
            $table->boolean('guest_password_set')->default(false)->after('access_warnings');
            $table->boolean('ssh_password_auth')->default(false)->after('guest_password_set');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('virtual_machines', function (Blueprint $table): void {
            $table->dropColumn([
                'guest_password_set',
                'ssh_password_auth',
            ]);
        });
    }
};
