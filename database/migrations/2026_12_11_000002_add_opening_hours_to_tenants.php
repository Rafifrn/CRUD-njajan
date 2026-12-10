<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Opening hours (WIB, same every day, may span midnight) + manual "tutup sementara". NULL hours = not set = open. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->time('opens_at')->nullable()->after('is_active');
            $table->time('closes_at')->nullable()->after('opens_at');
            $table->boolean('is_temporarily_closed')->default(false)->after('closes_at');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['opens_at', 'closes_at', 'is_temporarily_closed']);
        });
    }
};
