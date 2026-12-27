<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vm_locks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('virtual_machine_id')->constrained('virtual_machines')->cascadeOnDelete();
            $table->string('scope', 16)->index();
            $table->string('reason', 32);
            $table->text('note')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_source', 16);
            $table->timestamps();

            $table->unique(['virtual_machine_id', 'scope']);
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->string('status_reason', 32)->nullable()->after('status');
            $table->text('status_note')->nullable()->after('status_reason');
            $table->timestamp('status_changed_at')->nullable()->after('status_note');
            $table->foreignId('status_changed_by_id')->nullable()->after('status_changed_at')->constrained('users')->nullOnDelete();
            $table->string('status_changed_by_source', 16)->nullable()->after('status_changed_by_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vm_locks');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('status_changed_by_id');
            $table->dropColumn([
                'status_reason',
                'status_note',
                'status_changed_at',
                'status_changed_by_source',
            ]);
        });
    }
};
