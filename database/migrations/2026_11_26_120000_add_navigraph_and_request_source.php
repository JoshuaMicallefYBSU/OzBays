<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * VATSIM Radar integration:
     *  - bays.navigraph: the stand's Navigraph (AMDB) name, from the airport file's "Navigraph" key
     *  - bay_requests.source: where the pilot's bay choices were last set - "dashboard" or "radar"
     */
    public function up(): void
    {
        Schema::table('bays', function (Blueprint $table) {
            $table->string('navigraph')->nullable();
        });

        Schema::table('bay_requests', function (Blueprint $table) {
            $table->string('source', 20)->default('dashboard')->after('position');
        });
    }

    public function down(): void
    {
        Schema::table('bays', function (Blueprint $table) {
            $table->dropColumn(['navigraph']);
        });

        Schema::table('bay_requests', function (Blueprint $table) {
            $table->dropColumn(['source']);
        });
    }
};
