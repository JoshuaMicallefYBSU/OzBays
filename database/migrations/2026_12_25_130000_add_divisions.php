<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which division (config divisions.names) an airport is in, and an application is for. All were PAC until now. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['airports', 'contributor_applications'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->string('division', 10)->default('PAC')->index());
        }
    }

    public function down(): void
    {
        foreach (['airports', 'contributor_applications'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropIndex(['division']);
                $table->dropColumn('division');
            });
        }
    }
};
