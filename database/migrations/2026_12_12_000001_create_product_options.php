<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tenant-defined option groups per product (polymorphic by product_type + product_id, like order_items),
 * required calories, and the per-order-item snapshot of chosen options.
 * order_items.price keeps meaning "unit price actually charged" (= base + sum of deltas); unit_price repeats it
 * explicitly so reports can tell new rows (set) from legacy rows (null). options = [{group, option, price_delta}].
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_option_groups', function (Blueprint $table) {
            $table->id();
            $table->string('product_type', 10); // makanan | minuman
            $table->unsignedBigInteger('product_id');
            $table->string('name', 40);
            $table->string('selection', 10)->default('single'); // single | multiple
            $table->boolean('is_required')->default(false);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();

            $table->index(['product_type', 'product_id']);
        });

        Schema::create('product_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('product_option_groups')->cascadeOnDelete();
            $table->string('name', 40);
            $table->unsignedInteger('price_delta')->default(0); // rupiah, 0..1.000.000 (enforced in app)
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
        });

        foreach (['makanans', 'minumen'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->unsignedInteger('calories')->nullable());
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->json('options')->nullable();
            $table->unsignedInteger('unit_price')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn(['options', 'unit_price']));
        foreach (['makanans', 'minumen'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn('calories'));
        }
        Schema::dropIfExists('product_options');
        Schema::dropIfExists('product_option_groups');
    }
};
