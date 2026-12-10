<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Per-tenant daily queue number (resets at 00:00 Asia/Jakarta, assigned in app code under a tenant row lock).
 * Nullable: legacy orders are not backfilled. NULLs never collide in the unique index (MySQL 8 + sqlite).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->date('queue_date')->nullable()->after('order_date');
            $table->unsignedInteger('queue_number')->nullable()->after('queue_date');
            $table->unique(['tenant_id', 'queue_date', 'queue_number'], 'orders_tenant_queue_unique');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // MySQL needs an index on the tenant_id FK before the composite that serves it is dropped (error 1553)
            $table->index('tenant_id', 'orders_tenant_id_queue_idx');
            $table->dropUnique('orders_tenant_queue_unique');
        });
        // separate statement batch: sqlite rebuilds the table on dropColumn and would re-create the index twice
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['queue_date', 'queue_number']));
    }
};
