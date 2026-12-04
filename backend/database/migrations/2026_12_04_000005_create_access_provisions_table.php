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
        Schema::create('access_provisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vm_id')->constrained('virtual_machines')->cascadeOnDelete();
            $table->unsignedInteger('credential_revision')->default(1);
            $table->text('hashed_password')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['vm_id', 'credential_revision'], 'idx_access_provisions_vm_rev');
            $table->index('expires_at', 'idx_access_provisions_expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('access_provisions');
    }
};
