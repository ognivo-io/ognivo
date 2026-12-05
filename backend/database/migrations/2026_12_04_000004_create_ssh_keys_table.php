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
        Schema::create('ssh_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->text('public_key');
            $table->string('fingerprint', 128);
            $table->timestamps();

            $table->unique(['user_id', 'fingerprint'], 'uk_ssh_keys_user_fingerprint');
        });

        Schema::create('ssh_key_vm', function (Blueprint $table): void {
            $table->foreignId('ssh_key_id')->constrained('ssh_keys')->cascadeOnDelete();
            $table->foreignId('virtual_machine_id')->constrained('virtual_machines')->cascadeOnDelete();

            $table->primary(['ssh_key_id', 'virtual_machine_id'], 'pk_ssh_key_vm');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ssh_key_vm');
        Schema::dropIfExists('ssh_keys');
    }
};
