<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// AeroDataBox's gates next to AirLabs', while we decide between them. Nothing else reads it, so it can be dropped after.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aerodatabox_trial_flights', function (Blueprint $table) {
            $table->id();
            $table->string('airport', 4);
            $table->string('flight_number', 10);
            $table->dateTime('scheduled_at')->index();
            $table->string('departure', 4)->nullable();
            $table->string('callsign', 20)->nullable();
            $table->boolean('callsign_guessed')->default(false);
            $table->string('terminal', 50)->nullable();
            $table->string('gate', 50)->nullable();
            // Bay names and not ids, as re-importing an airport replaces its bays
            $table->string('bay')->nullable();
            $table->string('airlabs_callsign', 20)->nullable();
            $table->string('airlabs_terminal', 50)->nullable();
            $table->string('airlabs_gate', 50)->nullable();
            $table->string('airlabs_bay')->nullable();
            $table->string('result', 20)->nullable();
            $table->timestamps();

            $table->unique(['airport', 'flight_number', 'scheduled_at'], 'aerodatabox_trial_flight_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aerodatabox_trial_flights');
    }
};
