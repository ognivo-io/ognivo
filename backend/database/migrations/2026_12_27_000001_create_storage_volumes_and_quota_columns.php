<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_volumes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('host_id')->constrained('hosts')->restrictOnDelete();
            $table->foreignId('host_storage_pool_id')->constrained('host_storage_pools')->restrictOnDelete();
            $table->string('label', 63);
            $table->string('incus_name', 63);
            $table->string('incus_project', 64);
            $table->string('content_type', 16);
            $table->unsignedInteger('size_gb');
            $table->string('status', 32)->default('creating');
            $table->boolean('resources_held')->default(true);
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique(['host_id', 'host_storage_pool_id', 'incus_project', 'incus_name'], 'storage_volumes_incus_unique');
            $table->index(['user_id', 'status']);
            $table->index(['host_id', 'status']);
            $table->index(['host_storage_pool_id', 'status']);
        });

        Schema::create('storage_volume_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('storage_volume_id')->constrained('storage_volumes')->cascadeOnDelete();
            $table->foreignId('virtual_machine_id')->constrained('virtual_machines')->restrictOnDelete();
            $table->string('device_name', 14);
            $table->string('mount_path', 255)->nullable();
            $table->boolean('readonly')->default(false);
            $table->string('status', 32)->default('attaching');
            $table->text('error')->nullable();
            $table->timestamps();

            $table->unique('storage_volume_id');
            $table->unique(['virtual_machine_id', 'device_name'], 'storage_volume_attachments_vm_device_unique');
        });

        Schema::table('user_quotas', function (Blueprint $table): void {
            $table->integer('max_volumes')->default(0)->after('max_storage_gb');
            $table->integer('max_volume_storage_gb')->default(0)->after('max_volumes');
        });

        Schema::table('quota_groups', function (Blueprint $table): void {
            $table->integer('max_volumes')->default(0)->after('max_storage_gb');
            $table->integer('max_volume_storage_gb')->default(0)->after('max_volumes');
        });
    }

    public function down(): void
    {
        Schema::table('quota_groups', function (Blueprint $table): void {
            $table->dropColumn(['max_volumes', 'max_volume_storage_gb']);
        });

        Schema::table('user_quotas', function (Blueprint $table): void {
            $table->dropColumn(['max_volumes', 'max_volume_storage_gb']);
        });

        Schema::dropIfExists('storage_volume_attachments');
        Schema::dropIfExists('storage_volumes');
    }
};
