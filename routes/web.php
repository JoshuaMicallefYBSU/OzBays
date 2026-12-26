<?php

use App\Http\Controllers\AeroDataBoxTrialController;
use App\Http\Controllers\AirportsController;
use App\Http\Controllers\AssignmentLogController;
use App\Http\Controllers\BayRequestController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\ContributorApplicationController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FlightDisplayController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PageAccessController;
use App\Http\Controllers\PagesController;
use App\Http\Controllers\PartialsController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TestController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

// New Homepage
Route::get('/', [PagesController::class, 'Home'])->name('home')->middleware('track.pageview:home');

// Error Messages
Route::get('/404', function () {
    abort(404);
});
Route::get('/500', function () {
    abort(500);
});

// The privacy policy for every site is on OzSystems
Route::prefix('policy')->group(function () {
    Route::get('privacy', fn () => redirect()->away(config('ozsystems.url').'/policy/privacy'))->name('privacy.policy');
    Route::get('credits', [PagesController::class, 'Credits'])->name('policy.credits');
});

// API docs (VATSIM Radar integration)
Route::view('/developers/api', 'developers.api')->name('developers.api');

// Changelog
Route::get('/changelog', [ChangelogController::class, 'index'])->name('changelog.index');

// Airport Arrival Ladders
Route::get('/airports', [AirportsController::class, 'index'])->name('airportIndex');
Route::get('/airports/{icao}/flights/{callsign}/display', [FlightDisplayController::class, 'show'])->name('airport.flight-display');
Route::get('/airports/{icao}', [AirportsController::class, 'airportLadder'])->name('airportLadder')->middleware('track.pageview:airport_ladder');

// Maps
Route::get('/map', [MapController::class, 'index'])->name('mapIndex')->middleware('track.pageview:map');
Route::get('/map/embed', [MapController::class, 'embed'])->name('mapEmbed');
Route::get('/map/{icao}', [MapController::class, 'airportMap']);

// Team
Route::get('/team', [TeamController::class, 'index'])->name('team.index');

// News Articles
Route::get('/news', [NewsController::class, 'list'])->name('news.index');
Route::get('/news/{news}', [NewsController::class, 'show'])->name('news.show');

// Administration Actions
Route::prefix('admin')->group(function () {

    // Airport Information - each also checks the airport is in one of their divisions (DashboardController)
    Route::get('airport', [DashboardController::class, 'airportList'])->middleware(['auth', 'can:view data'])->name('dashboard.admin.airport.all');
    Route::middleware(['auth', 'can:import airports'])->group(function () {
        Route::get('airport/import', [DashboardController::class, 'airportImport'])->name('dashboard.admin.airport.import');
        Route::post('airport/import', [DashboardController::class, 'airportImportStore'])->name('dashboard.admin.airport.import.store');
        Route::get('airport/import/{token}', [DashboardController::class, 'airportImportReview'])->name('dashboard.admin.airport.import.review');
        Route::post('airport/import/{token}', [DashboardController::class, 'airportImportConfirm'])->name('dashboard.admin.airport.import.confirm');
        // Navigraph stand names for VATSIM Radar
        Route::get('airport/{icao}/navigraph', [DashboardController::class, 'airportNavigraph'])->name('dashboard.admin.airport.navigraph');
        Route::post('airport/{icao}/navigraph/match', [DashboardController::class, 'airportNavigraphMatch'])->name('dashboard.admin.airport.navigraph.match');
        Route::post('airport/{icao}/navigraph', [DashboardController::class, 'airportNavigraphApply'])->name('dashboard.admin.airport.navigraph.apply');
        Route::get('airport/{icao}/download', [DashboardController::class, 'airportDownload'])->name('dashboard.admin.airport.download');
    });
    Route::get('airport/{icao}', [DashboardController::class, 'airportView'])->middleware(['auth', 'can:view data'])->name('dashboard.admin.airport.view');
    Route::delete('airport/{icao}', [DashboardController::class, 'deleteAirport'])->middleware(['auth', 'can:delete airports'])->name('dashboard.admin.airport.delete');
    Route::get('airport/{icao}/{bay}', [DashboardController::class, 'bayView'])->middleware(['auth', 'can:view data'])->name('dashboard.admin.bay.view');
    Route::middleware(['auth', 'can:update status'])->group(function () {
        Route::post('airport/live-disable', [DashboardController::class, 'disableLiveAirport'])->name('dashboard.admin.airport.live-disable');
        Route::post('airport/live-activate', [DashboardController::class, 'activateLiveAirport'])->name('dashboard.admin.airport.live-activate');
        Route::post('airport/disable', [DashboardController::class, 'disableAirport'])->name('dashboard.admin.airport.disable');
        Route::post('airport/activate', [DashboardController::class, 'activateAirport'])->name('dashboard.admin.airport.activate');
    });
    // Route::post('airport/{icao}/update', [DashboardController::class, 'airportView'])->name('dashboard.admin.airport.update');
    // Route::post('airport/{icao}/approve', [DashboardController::class, 'airportView'])->name('dashboard.admin.airport.approve.change');

    // AeroDataBox trial - its gates next to AirLabs', for airports in their divisions
    Route::get('aerodatabox-trial', [AeroDataBoxTrialController::class, 'index'])->middleware(['auth', 'can:view data'])->name('dashboard.admin.aerodatabox-trial');

    // Aircraft Information
    Route::get('aircraft', [DashboardController::class, 'aircraftList'])->middleware(['auth', 'can:view admin'])->name('dashboard.admin.aircraft.all');
});

// News Administration
Route::prefix('admin/news')->middleware(['auth', 'can:manage news'])->group(function () {
    Route::get('/', [NewsController::class, 'index'])->name('dashboard.admin.news.index');
    Route::get('/create', [NewsController::class, 'create'])->name('dashboard.admin.news.create');
    Route::post('/', [NewsController::class, 'store'])->name('dashboard.admin.news.store');
    Route::get('/{news}/edit', [NewsController::class, 'edit'])->name('dashboard.admin.news.edit');
    Route::put('/{news}', [NewsController::class, 'update'])->name('dashboard.admin.news.update');
    Route::delete('/{news}', [NewsController::class, 'destroy'])->name('dashboard.admin.news.destroy');
});

// Contributor Applications Administration
Route::prefix('admin/applications')->middleware(['auth', 'can:review applications'])->group(function () {
    Route::get('/', [ContributorApplicationController::class, 'index'])->name('dashboard.admin.applications.index');
    Route::post('/{application}/approve', [ContributorApplicationController::class, 'approve'])->name('dashboard.admin.applications.approve');
    Route::post('/{application}/reject', [ContributorApplicationController::class, 'reject'])->name('dashboard.admin.applications.reject');
});

// Notification Administration
Route::prefix('admin/notifications')->middleware(['auth', 'can:send notifications'])->group(function () {
    Route::get('/', [NotificationController::class, 'adminIndex'])->name('dashboard.admin.notifications.index');
    Route::get('/create', [NotificationController::class, 'create'])->name('dashboard.admin.notifications.create');
    Route::post('/', [NotificationController::class, 'store'])->name('dashboard.admin.notifications.store');
    Route::get('/recipients', [NotificationController::class, 'recipients'])->name('dashboard.admin.notifications.recipients');
});

// Dashboard
// Public trial feedback - login required, 5 submissions an hour per user
Route::middleware('auth')->group(function () {
    Route::get('/provide-feedback', [FeedbackController::class, 'create'])->name('feedback.create');
    Route::post('/provide-feedback', [FeedbackController::class, 'store'])->middleware('throttle:5,60')->name('feedback.store');

    Route::get('/my-feedback', [FeedbackController::class, 'myIndex'])->name('feedback.my.index');
    Route::get('/my-feedback/{feedback}', [FeedbackController::class, 'myShow'])->name('feedback.my.show');
    Route::post('/my-feedback/{feedback}/reply', [FeedbackController::class, 'userReply'])->middleware('throttle:20,60')->name('feedback.my.reply');
});

// Feedback admin view
Route::prefix('dashboard/feedback')->middleware(['auth', 'can:view feedback'])->group(function () {
    Route::get('/', [FeedbackController::class, 'index'])->name('dashboard.feedback.index');
    Route::get('/{feedback}', [FeedbackController::class, 'show'])->name('dashboard.feedback.show');
    Route::post('/{feedback}/reply', [FeedbackController::class, 'reply'])->name('dashboard.feedback.reply');
    Route::post('/{feedback}/close', [FeedbackController::class, 'close'])->name('dashboard.feedback.close');
    Route::post('/{feedback}/reopen', [FeedbackController::class, 'reopen'])->name('dashboard.feedback.reopen');
});

// Bay assignment audit log - Developers only
Route::prefix('dashboard/logs')->middleware(['auth', 'can:view assignment logs'])->group(function () {
    Route::get('/', [AssignmentLogController::class, 'index'])->name('dashboard.logs.index');
    Route::get('/{icao}', [AssignmentLogController::class, 'show'])->name('dashboard.logs.show');
    Route::get('/{icao}/{callsign}/events', [AssignmentLogController::class, 'events'])->name('dashboard.logs.events');
});

// Page access stats - Developers only
Route::prefix('dashboard/page-access')->middleware(['auth', 'can:view page access'])->group(function () {
    Route::get('/', [PageAccessController::class, 'index'])->name('dashboard.pageAccess.index');
});

Route::prefix('dashboard')->middleware('auth')->group(function () {
    Route::get('', [DashboardController::class, 'index'])->name('dashboard.index')->middleware('track.pageview:dashboard');
    // OzBays' own settings. Everything else about an account, and Discord, is managed in OzSystems
    Route::get('/my-settings', [SettingsController::class, 'index'])->name('dashboard.settings.index');
    Route::put('/my-settings', [SettingsController::class, 'update'])->middleware('throttle:20,1')->name('dashboard.settings.update');
    Route::get('/discord', fn () => redirect()->away(config('ozsystems.url').'/profile#discord'))->name('dashboard.discord');
    Route::get('/contribute', [ContributorApplicationController::class, 'create'])->name('dashboard.contribute');
    Route::post('/contribute', [ContributorApplicationController::class, 'store'])->name('dashboard.contribute.store');
    Route::post('/contribute/withdraw', [ContributorApplicationController::class, 'withdraw'])->name('dashboard.contribute.withdraw');

    // Bay Requests - pilot picks up to 3 bays, in order, for the flight they're flying
    Route::get('/bay-requests', [BayRequestController::class, 'show'])->name('dashboard.bayRequests.show');
    Route::post('/bay-requests', [BayRequestController::class, 'save'])->middleware('throttle:60,1')->name('dashboard.bayRequests.save');
});

// Notifications
Route::prefix('notifications')->middleware('auth')->group(function () {
    Route::get('/', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/read-all', [NotificationController::class, 'readAll'])->name('notifications.readAll');
    Route::post('/{id}/mark-read', [NotificationController::class, 'markRead'])->name('notifications.markRead');
    Route::get('/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::get('/{id}', [NotificationController::class, 'show'])->name('notifications.show');
});

// Updates
// Re-imports every airport file (resets each airport's status to its file) - airport importers only
Route::get('/update/airports', [PagesController::class, 'AirportUpdate'])->middleware(['auth', 'can:import airports'])->name('airportsupdate');

// Runs every job in the request - local development only, never registered on the live site
if (app()->environment('local')) {
    Route::get('/test/vatsim-api', [TestController::class, 'Job'])->name('vatsimapi');
}

// Authentication - through OzSystems
Route::prefix('auth')->group(function () {
    Route::get('/sso/login', [AuthController::class, 'login'])->middleware('guest')->name('auth.sso.login');
    // Browsers remember /sso/login permanently redirecting here
    Route::get('/connect/login', [AuthController::class, 'login'])->middleware('guest');
    Route::get('/ozsystems/callback', [AuthController::class, 'callback'])->middleware(['guest', 'throttle:30,1'])->name('auth.ozsystems.callback');
    Route::get('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('auth.logout');
});

// PARTIALS SECTIONS
Route::prefix('partial')->group(function () {
    Route::get('/airport/ladder/{icao}', [PartialsController::class, 'updateLadder'])->name('airportLadderPartial');
    Route::get('/airports/{icao}/flights/{callsign}/display', [FlightDisplayController::class, 'partial'])->name('airport.flight-display.partial');
    Route::get('/dashboard/flight-info', [PartialsController::class, 'updateFlights'])->middleware('auth');
    Route::get('/home/airport-stats', [PartialsController::class, 'updateAirportStats']);
    Route::get('/notifications', [PartialsController::class, 'updateNotifications'])->middleware('auth');

});
