<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Auto-complete: an order that sat in 'selesai' (user-facing "Siap diambil") for N minutes becomes 'diambil'
 * (user-facing "Selesai"). ready_at = when it entered 'selesai'; completed_at = when it became 'diambil'.
 * Existing 'selesai' rows are back-filled with updated_at (the best available "became ready" time), so they
 * complete on the first scheduler run instead of staying "ready" forever.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('ready_at')->nullable()->after('status');
            $table->timestamp('completed_at')->nullable()->after('ready_at');
            $table->index(['status', 'ready_at'], 'orders_status_ready_at_index');
        });

        DB::table('orders')->where('status', 'selesai')->update(['ready_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex('orders_status_ready_at_index'));
        // separate batch: sqlite rebuilds the table on dropColumn
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['ready_at', 'completed_at']));
    }
};
