<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->string('name', 100)->nullable()->after('id');
            $table->string('description', 500)->nullable()->after('name');
            $table->text('secret')->change();
        });

        DB::table('webhook_endpoints')
            ->select(['id', 'secret'])
            ->orderBy('id')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    if (! is_string($row->secret) || $row->secret === '') {
                        continue;
                    }

                    try {
                        Crypt::decryptString($row->secret);
                    } catch (Throwable) {
                        DB::table('webhook_endpoints')
                            ->where('id', $row->id)
                            ->update(['secret' => Crypt::encryptString($row->secret)]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn(['name', 'description']);
        });
    }
};
