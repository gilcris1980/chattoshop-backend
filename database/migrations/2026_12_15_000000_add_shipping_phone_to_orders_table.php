<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Idempotent: safely no-ops if shipping_phone already exists (for example,
        // if the owner manually added it in Neon before backend deployment).
        if (! Schema::hasColumn('orders', 'shipping_phone')) {
            Schema::table('orders', function (Blueprint $table) {
                // Store the phone number submitted at checkout on the order itself,
                // so each order retains the shipping phone that was current when it
                // was placed. Nullable: historical orders placed before this column
                // existed will have NULL here and must not be backfilled.
                $table->string('shipping_phone', 20)->nullable()->after('shipping_address');
            });
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['shipping_phone']);
        });
    }
};
