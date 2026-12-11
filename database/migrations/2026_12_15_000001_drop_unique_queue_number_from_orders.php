<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Queue numbers are now taken from the tenant's ACTIVE orders (max + 1, back to 1 when none are active; docs/adr/0003),
 * so the same number legitimately repeats within a day: (tenant_id, queue_date, queue_number) can no longer be unique.
 * MySQL 8 has no partial unique index; the tenant row lock in checkout / walk-in is what keeps active numbers distinct.
 *
 * Order matters on MySQL: the unique index is the one serving the tenant_id foreign key, so a replacement index that
 * starts with tenant_id is created BEFORE the unique one is dropped (else error 1553). The new index also serves
 * the "largest active number of this tenant" lookup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['tenant_id', 'status', 'queue_number'], 'orders_tenant_active_queue_idx');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_tenant_queue_unique');
        });
    }

    public function down(): void
    {
        // Numbers may now repeat; the old unique index can only come back once repeats are gone.
        // Later duplicates of (tenant, day, number) lose their number (NULL = "legacy, no number"); the oldest keeps it.
        $later = DB::table('orders as o')
            ->join('orders as p', fn ($j) => $j->on('p.tenant_id', 'o.tenant_id')->on('p.queue_date', 'o.queue_date')->on('p.queue_number', 'o.queue_number')->whereColumn('p.id', '<', 'o.id'))
            ->whereNotNull('o.queue_number')
            ->distinct()->pluck('o.id');
        foreach ($later->chunk(500) as $ids) {
            DB::table('orders')->whereIn('id', $ids)->update(['queue_number' => null]);
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->unique(['tenant_id', 'queue_date', 'queue_number'], 'orders_tenant_queue_unique');
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_tenant_active_queue_idx');
        });
    }
};
