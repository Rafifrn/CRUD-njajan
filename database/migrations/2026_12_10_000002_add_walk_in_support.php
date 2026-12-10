<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Kasir walk-in orders + audit trail.
 * - Plain string columns (validated in app code) instead of ENUM: adding a value later is a
 *   no-op on MySQL 8 instead of an ALTER ... MODIFY ENUM table rebuild.
 * - Only additive changes: safe on MySQL 8 and sqlite, no ->change().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('source', 16)->default('online')->after('tenant_id'); // online | walk_in
            $table->string('customer_name', 100)->nullable()->after('source');
            $table->string('customer_phone', 20)->nullable()->after('customer_name');
            $table->foreignId('created_by')->nullable()->after('customer_phone')->constrained('users')->nullOnDelete();

            // tenant queue (tenant_id + day) and per-tenant month/day ranges; leftmost prefix also serves the tenant FK
            $table->index(['tenant_id', 'order_date'], 'orders_tenant_date_idx');
            // admin all-tenant date ranges
            $table->index('order_date', 'orders_date_idx');
        });

        Schema::table('payments', function (Blueprint $table) {
            // payments.method already exists: xendit_bypass | cash | qris_static | <xendit channel>
            $table->decimal('cash_received', 14, 2)->nullable()->after('amount');
            $table->decimal('change_amount', 14, 2)->nullable()->after('cash_received');
            $table->foreignId('received_by')->nullable()->after('change_amount')->constrained('users')->nullOnDelete();
        });

        Schema::create('order_status_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['order_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_logs');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('received_by');
            $table->dropColumn(['cash_received', 'change_amount']);
        });

        Schema::table('orders', function (Blueprint $table) {
            // MySQL silently drops the FK's implicit tenant_id index once the composite exists,
            // so give the FK an index back before dropping the composite (else error 1553).
            $table->index('tenant_id', 'orders_tenant_id_idx');
            $table->dropIndex('orders_tenant_date_idx');
            $table->dropIndex('orders_date_idx');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['source', 'customer_name', 'customer_phone']);
        });
    }
};
