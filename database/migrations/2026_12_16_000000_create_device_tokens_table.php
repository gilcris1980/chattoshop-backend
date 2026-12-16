<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Safe when the table/index has already been created manually in Neon.
        if (!Schema::hasTable('device_tokens')) {
            Schema::create('device_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
                $table->string('fcm_token')->unique();
                $table->string('device_id')->nullable();
                $table->string('device_type')->nullable(); // 'web' | 'android' | 'ios'
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'device_type']);
            });
        } elseif (!Schema::hasColumn('device_tokens', 'device_type')) {
            // Table exists but may be missing columns from an earlier manual creation.
            Schema::table('device_tokens', function (Blueprint $table) {
                if (!Schema::hasColumn('device_tokens', 'device_id')) {
                    $table->string('device_id')->nullable();
                }
                if (!Schema::hasColumn('device_tokens', 'device_type')) {
                    $table->string('device_type')->nullable();
                }
                if (!Schema::hasColumn('device_tokens', 'last_used_at')) {
                    $table->timestamp('last_used_at')->nullable();
                }
            });
        }

        // Ensure the index exists even if the table was created manually.
        if (Schema::hasTable('device_tokens')) {
            $indexName = 'device_tokens_user_id_device_type_index';
            $existingIndexes = \Illuminate\Support\Facades\DB::select(
                "SELECT indexname FROM pg_indexes WHERE tablename = 'device_tokens' AND indexname = ?",
                [$indexName]
            );
            if (empty($existingIndexes)) {
                Schema::table('device_tokens', function (Blueprint $table) {
                    $table->index(['user_id', 'device_type'], $indexName);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
