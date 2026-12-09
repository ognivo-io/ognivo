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
        Schema::table('service_tokens', function (Blueprint $table): void {
            $table->string('token_prefix', 16)->nullable()->after('name');
            $table->string('description', 500)->nullable()->after('token_prefix');
            $table->unsignedInteger('rate_limit_per_minute')->default(60)->after('abilities');
            $table->timestamp('revoked_at')->nullable()->after('expires_at');
            $table->foreignId('revoked_by_user_id')
                ->nullable()
                ->after('created_by_user_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->foreignId('service_token_id')
                ->nullable()
                ->after('user_id')
                ->constrained('service_tokens')
                ->cascadeOnDelete();
            $table->unique(['service_token_id', 'key'], 'idempotency_keys_service_token_id_key_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('idempotency_keys', function (Blueprint $table): void {
            $table->dropForeign(['service_token_id']);
            $table->dropUnique('idempotency_keys_service_token_id_key_unique');
            $table->dropColumn('service_token_id');
        });

        Schema::table('service_tokens', function (Blueprint $table): void {
            $table->dropForeign(['revoked_by_user_id']);
            $table->dropColumn([
                'token_prefix',
                'description',
                'rate_limit_per_minute',
                'revoked_at',
                'revoked_by_user_id',
            ]);
        });
    }
};
