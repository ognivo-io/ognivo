<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedInteger('session_version')->default(1)->after('remember_token');
        });

        Schema::create('user_two_factor_methods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('method', 32);
            $table->string('status', 32);
            $table->text('secret')->nullable();
            $table->unsignedBigInteger('last_totp_timestamp')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'status'], 'uk_user_2fa_user_status');
            $table->index(['user_id', 'method'], 'idx_user_2fa_user_method');
        });

        Schema::create('user_two_factor_recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('code_hash', 255);
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'used_at'], 'idx_2fa_recovery_user_used');
        });

        Schema::create('two_factor_email_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 32);
            $table->string('target_email', 255);
            $table->string('code_hash', 64);
            $table->string('code_salt', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(
                ['user_id', 'purpose', 'consumed_at', 'invalidated_at', 'expires_at'],
                'idx_2fa_email_codes_lookup'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_email_codes');
        Schema::dropIfExists('user_two_factor_recovery_codes');
        Schema::dropIfExists('user_two_factor_methods');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('session_version');
        });
    }
};
