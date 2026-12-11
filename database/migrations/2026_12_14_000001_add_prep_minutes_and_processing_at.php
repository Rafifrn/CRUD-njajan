<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ETA support: the tenant enters "estimasi waktu siap" per product (prep_minutes, nullable so legacy rows keep working
 * via config('njajan.default_prep_minutes')), every order item snapshots it, and orders remember when they entered 'diproses'.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['makanans', 'minumen', 'order_items'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->unsignedSmallInteger('prep_minutes')->nullable());
        }
        Schema::table('orders', fn (Blueprint $table) => $table->timestamp('processing_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('processing_at'));
        foreach (['makanans', 'minumen', 'order_items'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn('prep_minutes'));
        }
    }
};
