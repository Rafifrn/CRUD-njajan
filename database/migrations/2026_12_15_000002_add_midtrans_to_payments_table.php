<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Round 7: Midtrans Snap replaces the bypass (docs/adr/0004). One migration, valid on sqlite and MySQL 8:
 * plain nullable/default columns plus one unique index (MySQL allows many NULLs in a unique index). Nothing is dropped:
 * xendit_invoice_id and invoice_url stay for old rows. orders.status is a free string, so the new status needs no schema change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('provider', 16)->default('midtrans')->after('group_code'); // midtrans | bypass | manual | xendit
            $table->string('gateway_order_id', 50)->nullable()->unique()->after('provider'); // what Midtrans sees: {group_code}-{attempt}
            $table->string('snap_token')->nullable()->after('gateway_order_id');
            $table->string('gateway_transaction_id')->nullable()->after('snap_token');
            $table->timestamp('expires_at')->nullable()->after('paid_at');
            $table->string('gateway_status', 32)->nullable()->after('expires_at'); // raw transaction_status
            $table->unsignedTinyInteger('attempts')->default(0)->after('gateway_status');
        });

        // existing rows predate the gateway: label them by what they were
        DB::table('payments')->update(['provider' => 'xendit']);
        DB::table('payments')->whereNull('xendit_invoice_id')->where(fn ($q) => $q->whereNull('method')->orWhere('method', 'xendit_bypass'))->update(['provider' => 'bypass']);
        DB::table('payments')->whereNull('xendit_invoice_id')->whereIn('method', ['cash', 'qris_static'])->update(['provider' => 'manual']);
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropUnique(['gateway_order_id']));
        Schema::table('payments', fn (Blueprint $table) => $table->dropColumn(['provider', 'gateway_order_id', 'snap_token', 'gateway_transaction_id', 'expires_at', 'gateway_status', 'attempts']));
    }
};
