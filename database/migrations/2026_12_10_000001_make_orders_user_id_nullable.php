<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Deleting a user must not delete their orders (sales history / omzet).
 * user_id becomes nullable + ON DELETE SET NULL; walk-in (kasir) orders also have no customer account.
 * The FK is dropped and re-added around ->change(), and ->change() restates every attribute
 * (https://laravel.com/docs/12.x/migrations#modifying-columns).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    /**
     * Restores the CASCADE FK. The column stays nullable: NOT NULL cannot be restored
     * once orders without a user (walk-in, deleted users) exist.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
