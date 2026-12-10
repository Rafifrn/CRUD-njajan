<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Soft delete for menu items: a deleted item disappears from every Eloquent query (order page,
 * checkout, kasir, tenant list) while rows referenced by order_items.product_id stay intact.
 * Additive and nullable only: safe on MySQL 8 without a table rebuild.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['makanans', 'minumen'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->softDeletes());
        }
    }

    public function down(): void
    {
        foreach (['makanans', 'minumen'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropSoftDeletes());
        }
    }
};
