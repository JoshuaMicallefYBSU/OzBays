<?php

use Illuminate\Support\Facades\Schedule;
use App\Jobs\AerodromeUpdates;
use App\Jobs\BayAllocation;
use App\Jobs\FlightData;
use App\Jobs\LiveBaysJob;
use App\Models\AssignmentLog;

// The server only runs `schedule:run` from cron (no queue worker), so every job runs right here on the
// sync connection instead of being pushed to a queue nothing reads.

### MINUTE BY MINUTE UPDATES
// Flight Details
Schedule::job(new FlightData, null, 'sync')->everyMinute();
Schedule::job(new BayAllocation, null, 'sync')->everyMinute();


### EVERY FIVE MINUTES
// The temporary copy of accounts from OzSystems
// At :01, :06, ...: each site syncs in its own minute (OzBays 1, OzPAX 2, OzServer 4), so OzSystems never gets all three at once
Schedule::command('ozsystems:sync')->cron('1-59/5 * * * *')->withoutOverlapping()->when(fn () => \App\Services\OzSystems\OzSystemsClient::connected());


### DAILY
// Assignment logs over 30 days old, at 17:15z - the middle of the Australian night
Schedule::command('model:prune', ['--model' => [AssignmentLog::class]])->dailyAt('17:15')->withoutOverlapping();


### LIVE BAYS (IRL gate assignments from AirLabs)
// Every 30 minutes from 19z to 12z (the Australian day), then every 2 hours overnight.
// Last in the file because it can take a while and the tasks above run first in the same schedule:run.
Schedule::job(new LiveBaysJob, null, 'sync')->cron('5,35 0-11,19-23 * * *')->withoutOverlapping(30);
Schedule::job(new LiveBaysJob, null, 'sync')->cron('5 12,14,16,18 * * *')->withoutOverlapping(30);
