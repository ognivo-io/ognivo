<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('roles')->insertOrIgnore([
            [
                'name' => 'admin',
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'customer',
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if (DB::table('users')->exists()) {
            $hasSetupState = DB::table('system_settings')
                ->whereIn('key', ['setup.completed_at', 'setup.dismissed_at'])
                ->exists();

            if (! $hasSetupState) {
                DB::table('system_settings')->insertOrIgnore([
                    'key' => 'setup.completed_at',
                    'value' => json_encode($now->toISOString()),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Intentionally preserve roles and setup completion state on rollback.
    }
};
