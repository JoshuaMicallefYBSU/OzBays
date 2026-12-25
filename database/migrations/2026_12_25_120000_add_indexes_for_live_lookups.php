<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Columns the per-minute jobs and polled pages look rows up by, which were all full table scans
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->index('callsign');
            $table->index('cid');
        });

        Schema::table('bays', function (Blueprint $table) {
            $table->index(['airport', 'status']);
            $table->index('callsign');
        });

        Schema::table('flight_live_bay', function (Blueprint $table) {
            $table->index('callsign');
        });
    }

    public function down(): void
    {
        Schema::table('flights', function (Blueprint $table) {
            $table->dropIndex(['callsign']);
            $table->dropIndex(['cid']);
        });

        Schema::table('bays', function (Blueprint $table) {
            $table->dropIndex(['airport', 'status']);
            $table->dropIndex(['callsign']);
        });

        Schema::table('flight_live_bay', function (Blueprint $table) {
            $table->dropIndex(['callsign']);
        });
    }
};
