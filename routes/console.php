<?php

use Illuminate\Support\Facades\Schedule;
use App\Jobs\AerodromeUpdates;
use App\Jobs\BayAllocation;
use App\Jobs\FlightData;
use App\Jobs\LiveBaysJob;

### MINUTE BY MINUTE UPDATES
// Flight Details
Schedule::job(new FlightData)->everyMinute();
Schedule::job(new BayAllocation)->everyMinute();


### LIVE BAYS (IRL gate assignments from AirLabs)
// Every 30 minutes from 19z to 12z (the Australian day), then every 2 hours overnight
Schedule::job(new LiveBaysJob)->cron('5,35 0-11,19-23 * * *');
Schedule::job(new LiveBaysJob)->cron('5 12,14,16,18 * * *');


### EVERY FIVE MINUTES
// The temporary copy of accounts from OzSystems
Schedule::command('ozsystems:sync')->everyFiveMinutes()->when(fn () => \App\Services\OzSystems\OzSystemsClient::connected());
