<?php

use App\Http\Controllers\APIController;
use App\Http\Controllers\Api\PilotStatsController;
use App\Http\Controllers\Api\RadarController;
use App\Http\Middleware\RadarToken;
use App\Http\Controllers\ChangelogController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    Route::get('/flights/live', [APIController::class, 'liveFlights']);
    Route::get('/bays/live', [APIController::class, 'liveBays']);
    Route::get('/ozstrips', [APIController::class, 'OzStrips']);
    Route::get('/ozstrips/cdm', [APIController::class, 'OzStripsCDM']);

    // Where one pilot has parked, for the OzSystems bot's /stats. Bearer token only.
    Route::get('/pilot-stats', PilotStatsController::class)->middleware('throttle:60,1');

    // VATSIM Radar integration - documented at /developers/api
    Route::prefix('radar')->group(function () {
        // Public
        Route::middleware('throttle:120,1')->group(function () {
            Route::get('/flights', [RadarController::class, 'flights']);
            Route::get('/bays/{icao?}', [RadarController::class, 'bays']);
            Route::get('/airports', [RadarController::class, 'airports']);
            Route::get('/airports/{icao}', [RadarController::class, 'airport']);
        });

        // Radar's token - set a pilot's bay requests (one server making calls for every pilot, so a higher limit)
        Route::middleware([RadarToken::class, 'throttle:600,1'])->group(function () {
            Route::get('/pilots/{cid}/bay-requests', [RadarController::class, 'showRequests'])->whereNumber('cid');
            Route::put('/pilots/{cid}/bay-requests', [RadarController::class, 'saveRequests'])->whereNumber('cid');
            Route::delete('/pilots/{cid}/bay-requests', [RadarController::class, 'clearRequests'])->whereNumber('cid');
        });
    });
});

// Webhook used by the discord-notify GitHub Action to record merged PRs
Route::post('/changelog', [ChangelogController::class, 'store'])->name('changelog.store');
