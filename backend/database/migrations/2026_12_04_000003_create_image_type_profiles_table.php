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
        Schema::create('image_type_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('image_id')->constrained('images')->cascadeOnDelete();
            $table->string('instance_type', 32);
            $table->boolean('has_cloud_init')->default(false);
            $table->string('cloud_init_alias_override', 255)->nullable();
            $table->boolean('has_agent')->default(false);
            $table->boolean('agent_requires_cdrom')->default(false);
            $table->string('ssh_server', 16)->default('absent');
            $table->string('default_user', 64)->nullable();
            $table->string('capabilities_source', 16)->default('unknown');
            $table->json('discovered_metadata')->nullable();
            $table->timestamps();

            $table->unique(['image_id', 'instance_type'], 'uk_image_type_profiles_image_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('image_type_profiles');
    }
};
