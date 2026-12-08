<?php

namespace App\Jobs;

use App\Models\Airline;
use App\Models\Airports;
use App\Models\AssignmentLog;
use App\Models\BayAllocations;
use App\Models\BayConflicts;
use App\Models\BayRequest;
use App\Models\Bays;
use App\Models\FlightLiveBays;
use App\Models\FlightLogs;
use App\Models\Flights;
use App\Models\MissingAircraftType;
use App\Models\User;
use App\Services\OzSystems\Members;
use App\Services\OzSystems\OzSystemsClient;
use App\Services\AircraftSizes;
use App\Services\AirportFlightState;
use App\Services\DiscordClient;
use App\Services\HoppieClient;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

class BayAllocation implements ShouldQueue
{
    use Queueable;

    // Aircraft this close to their arrival have bay conflicts resolved immediately rather than waiting 4 mins
    private const IMMEDIATE_REASSIGN_RADIUS_NM = 5;

    protected array $freightOnlyTypes = [];

    // Types never assigned a bay (Helicopters etc) - they can still occupy one when parked on it
    protected array $ignoredTypes = [];

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $test = [];

        // Keep the OzBays Hoppie station logged in (runs every minute with this job) - Production only
        if (env('APP_ENV') == 'production') {
            app(HoppieClient::class)->logon();
        }

        // ########### 1. Check Bay Status = Either Occupied, Or Empty

        // JSON Aircraft File
        $jsonPath = public_path('config/aircraft.json');
        $rawJson = json_decode(File::get($jsonPath), true);

        // Freight Information
        $this->freightOnlyTypes = [];
        if (is_array($rawJson) && isset($rawJson['FreightOnly']) && is_array($rawJson['FreightOnly'])) {
            $this->freightOnlyTypes = array_values(array_unique(array_map('strtoupper', $rawJson['FreightOnly'])));
        }

        // Ignored Types (Helicopters etc)
        $this->ignoredTypes = [];
        if (is_array($rawJson) && isset($rawJson['Ignored']) && is_array($rawJson['Ignored'])) {
            $this->ignoredTypes = array_values(array_unique(array_map('strtoupper', $rawJson['Ignored'])));
        }

        $aircraftJSON = [];
        $priorityIndex = 0;

        foreach ($rawJson as $groupKey => $types) {

            // Skip allocation metadata
            if (str_starts_with($groupKey, 'AllocationInfo_')) {
                continue;
            }

            if ($groupKey === 'FreightOnly' || $groupKey === 'Ignored') {
                continue;
            }

            if (! is_array($types)) {
                continue;
            }

            // Ensure numeric indexing and preserve order
            $aircraftJSON[$priorityIndex] = array_values(array_unique($types));

            $priorityIndex++;
        }

        // Initialise all Variables
        $allFlights = Flights::with('assignedBay')->get(); // Used to check for any slots that were assigned, and then the aircraft diverted.
        $flights = Flights::where('online', 1)->orderBy('distance', 'desc')->get();
        $airports = Airports::all()->keyBy('icao');
        $bays = Bays::all();

        if (env('APP_DEBUG') == true) {
            $discordChannel = config('services.discord.'.env('APP_ENV').'.bay_assign');
        } else {
            $discordChannel = config('services.discord.'.env('APP_ENV').'.bay_assign');
        }

        $initialAssignment = false;
        $occupiedBays = []; // List of all bays currently with an Aircraft parked in them
        $baysInside = [];
        $unscheduledArrivals = []; // List of all Arrivals within 300NM with no gate assigned
        $recomputeAircraft = []; // All Aircraft requiring Bay Recompute

        // # BAY OCCUPANCY CHECKER - This needs to be done first everytime.
        // Set all bays as clear (will be propogated through shortly) - one query rather than saving every bay
        Bays::query()->update(['clear' => 1]);

        // dd($flights);

        // Get all the Bay Data from All Flights
        foreach ($flights as $ac) {

            $dist = $this->airportDistance($ac->lat, $ac->lon, $airports);

            // Aircraft must be stationary to be occupying a bay
            if ($dist['ICAO'] !== null && (float) $ac->speed < AirportFlightState::STATIONARY_SPEED_KTS) {
                $parkedBay = null; // Closest bay to the aircraft, for the flight log
                $parkedDistance = null;

                // Search through every single bay to see if there are any presently being occupied.
                foreach ($bays as $bay) {

                    // Only do calculations for bays at the airport of interest
                    if ($bay->airport !== $dist['ICAO']) {
                        continue;
                    }

                    // Calculate Aircraft Distance from all bays at the airport
                    $distance = $this->BayDistanceChecker(
                        $ac->lat, $ac->lon, $bay->lat, $bay->lon
                    );

                    // Find all bays within the
                    if ($distance <= 30) {

                        $baysInside[] = $bay->bay;

                        if ($parkedDistance === null || $distance < $parkedDistance) {
                            $parkedBay = $bay;
                            $parkedDistance = $distance;
                        }

                        $core = $this->bayCore($bay->bay);

                        $acBays = Bays::where('airport', $dist['ICAO'])
                            ->whereRaw(
                                'bay REGEXP ?',
                                ['^'.$core.'(?!\\d)([A-Z])?$']
                            )
                            ->get();

                        foreach ($acBays as $acb) {
                            $occupiedBays[$acb->id] = [
                                'callsign_id' => $ac->id, // ID
                                'callsign' => $ac->callsign, // ID
                                'cid' => $ac->cid,
                                'bay_id' => $acb->id,
                                'bay_name' => $acb->bay,
                                'bay_core' => $core,
                                'type' => $ac->type,
                                'airport' => $dist['ICAO'],
                            ];
                        }

                        // Mark bay as occupied
                        $acBays->each(function ($bay) use ($ac) {
                            $bay->update([
                                'callsign' => $ac->callsign,
                                'status' => 2,
                                'clear' => 0,
                            ]);
                        });

                        $ac->arrived_at ??= Carbon::now('UTC');
                        $ac->save();
                    }

                }

                if ($parkedBay !== null) {
                    $this->recordParkedBay($ac, $parkedBay, $dist['ICAO']);
                }
            }

            // Does an arrival aircraft require bay assignment?
            // Ignored types (Helicopters etc) are never assigned a bay, but still block one above if parked on it
            $isIgnoredType = in_array(strtoupper((string) $ac->ac), $this->ignoredTypes, true);

            if (! $isIgnoredType && (empty($ac->assignedBay) || $ac->assignedBay->isEmpty()) && $ac->speed > 80 && $ac->status == 'On Approach' && $ac->eibt !== null) {
                $unscheduledArrivals[] = ['cs' => $ac->callsign, 'cs_id' => $ac->id, 'dep' => $ac->dep, 'arr' => $ac->arr, 'ac' => $ac->ac, 'elt' => $ac->elt, 'eibt' => $ac->eibt, 'ac_model' => $ac];
            }
        }

        // # Bays that were blocked, but are now free from any aircraft --- Clear Bay & Delete AC Slot
        $clearBays = Bays::where('status', 2)->where('clear', 1)->with('FlightInfo')->get();

        foreach ($clearBays as $bay) {

            // dd($clearBays);

            // Remove all slots for Departure - They have now left the gate
            if ($bay->FlightInfo !== null) {
                $slotsClear = BayAllocations::where('callsign', $bay->FlightInfo->id)->get();
                foreach ($slotsClear as $slot) {
                    $slot->delete();
                }
            }

            // // Update the bay as available
            $bay->status = null;
            $bay->callsign = null;
            $bay->save();
        }

        // Bays with planned arrivals. Check Slots and update status as required
        $bookedBays = Bays::where('status', 1)->get();
        foreach ($bookedBays as $bay) {
            // Any slot allocations? if not, then set bay as available
            if (empty($bay->arrivalSlots) || $bay->arrivalSlots->isEmpty()) {
                $bay->status = null;
                $bay->callsign = null;
                $bay->save();
            }
        }

        // Check and see if a airport Airport does not match the FlightPlan Arrival. If that is the case, delete the slot
        foreach ($allFlights as $flight) {

            if (! $flight->relationLoaded('assignedBay') || $flight->assignedBay->isEmpty()) {
                continue;
            }

            foreach ($flight->assignedBay as $bay) {
                if ($bay->airport !== $flight->arr && $flight->arr !== null && $bay->status == 'PLANNED' && $flight->id == $bay->callsign) {
                    echo "Found invalid bay for {$flight->callsign}\n";

                    $bay->delete();

                    AssignmentLog::record($bay->airport, $flight->callsign, 'diverted', 'Diverted/refiled away - Bay '.$bay->bay_core.' released', [
                        'released_bay' => $bay->bay_core, 'new_arr' => $flight->arr,
                    ], $flight->cid);

                    $discord = app(DiscordClient::class);
                    try {
                        $discord->sendMessageWithEmbed($discordChannel, 'Aircraft Diversion / Refile | '.$flight->callsign, 'Aircraft has diverted to another aerodrome, or reconnected with a different destination. Bay '.$bay->bay_core.' at '.$bay->airport.' has now been marked as available.', 'fc1c03');
                    } catch (\Exception $e) {
                        // if discord fails, log the error, but don't kill the whole job
                        Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
                    }
                    break;
                }
            }
        }

        // Check for Aircraft that have overflown their arrival airport - still filed to
        // the same destination and still airborne, but now further away than the release
        // radius. A bay is only ever assigned once a flight is "On Approach" (< 200NM), so
        // seeing it beyond that radius again means it flew past without landing. Release
        // the PLANNED bay slot(s) rather than leaving them blocked until the flight
        // eventually goes fully offline.
        foreach ($allFlights as $flight) {

            if (! $flight->relationLoaded('assignedBay') || $flight->assignedBay->isEmpty()) {
                continue;
            }

            if ($flight->speed === null || (float) $flight->speed <= AirportFlightState::AIRBORNE_SPEED_KTS) {
                continue;
            }

            if ($flight->distance === null || (float) $flight->distance <= AirportFlightState::OVERFLIGHT_RELEASE_RADIUS_NM) {
                continue;
            }

            $plannedSlots = $flight->assignedBay->filter(
                fn ($bay) => $bay->status === 'PLANNED' && $flight->id == $bay->callsign
            );

            if ($plannedSlots->isEmpty()) {
                continue;
            }

            echo "Overflight detected for {$flight->callsign} - releasing bay(s), now {$flight->distance}NM from {$flight->arr}\n";

            $firstSlot = $plannedSlots->first();

            foreach ($plannedSlots as $slot) {
                $slot->delete();
            }

            AssignmentLog::record($flight->arr, $flight->callsign, 'overflight', 'Overflew '.$flight->arr.' - Bay '.$firstSlot->bay_core.' released', [
                'released_bay' => $firstSlot->bay_core, 'distance_nm' => $flight->distance,
            ], $flight->cid);

            $discord = app(DiscordClient::class);
            try {
                $discord->sendMessageWithEmbed($discordChannel, 'Overflight of '.$flight->arr.' | '.$flight->callsign, 'Aircraft has overflown '.$flight->arr.' and is now '.round($flight->distance).'NM away. Bay '.$firstSlot->bay_core.' at '.$firstSlot->airport.' has now been marked as available.', 'fc1c03');
            } catch (\Exception $e) {
                // if discord fails, log the error, but don't kill the whole job
                Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
            }
        }

        // ########### 2. Update Slot Infromation for Aircraft on the Ground!

        // Slot Allocation - Check it exists for the aircraft at the bay
        // ## - Allows for Scheduler to understand what aircraft actually are on the ground, and not slot any arrivals on that bay inside the alotted slot time.
        // Bay IDs a BayAllocations row was freshly created for this tick - i.e. the aircraft just
        // blocked this bay for the first time. Used below to log the parking event exactly once,
        // rather than every minute the aircraft remains parked.
        $newlyOccupiedBays = [];

        foreach ($occupiedBays as $bayInfo) {

            // Look if there is a slot for the aircraft
            $slot = BayAllocations::where('bay', $bayInfo['bay_id'])->where('callsign', $bayInfo['callsign_id'])->get();

            // dd($slot);

            if ($slot->isEmpty()) {

                $eobt = $this->bayTimeCalcs($bayInfo['type']);

                BayAllocations::create([
                    'airport' => $bayInfo['airport'],
                    'bay' => $bayInfo['bay_id'],
                    'bay_core' => $bayInfo['bay_core'],
                    'callsign' => $bayInfo['callsign_id'],
                    'status' => 'OCCUPIED',
                    'eibt' => Carbon::now(),
                    'eobt' => $eobt,
                ]);

                $newlyOccupiedBays[$bayInfo['bay_id']] = true;
            }
        }

        // ########### 3. Check Planned Slots for Bay Conflicts & Reassignment

        // ## - ENR Aircraft wait 3mins before reassignment

        // Loop through each $occupiedBays and see if there are any slots that do not match the Aircraft
        // - If there are, we need to add the aircraft to the bay_conficts table, and later on do some reassignment.
        $data = [];

        foreach ($occupiedBays as $departure) {

            // dd($occupiedBays);

            // Bay names repeat between airports (YMML/YSSY both have D1-D9, YBBN/YPAD/YPPH all have 15-23), so
            // only planned slots at the airport this aircraft is parked at can conflict with it
            $futureSlots = BayAllocations::where('status', 'PLANNED')
                ->where('airport', $departure['airport'])
                ->where('bay_core', $departure['bay_core'])
                ->with('BayInfo')
                ->get();
            if (empty($futureSlots) || $futureSlots->isEmpty()) {

                // Aircraft has parked at bay that is either their scheduled, or a unscheduled bay
                echo 'No Planned Slots for '.$departure['airport'].', '.$departure['bay_name'].' where '.$departure['callsign'].' is parked <br>';

                // Check for any Old Planned Slots, and delete them if so
                $oldSlots = BayAllocations::where('status', 'PLANNED')->where('callsign', $departure['callsign_id'])->get();
                if (empty($oldSlots) || $oldSlots->isEmpty()) {
                    // Don't need to do anything. They parked and do not have an arrival slot
                    if (isset($newlyOccupiedBays[$departure['bay_id']])) {
                        AssignmentLog::record($departure['airport'], $departure['callsign'], 'parked', 'Parked on Bay '.$departure['bay_name'], [
                            'bay' => $departure['bay_name'],
                        ], $departure['cid']);
                    }
                } else {
                    echo ' - Checked: Aicraft has arrived and parked on incorrect bay <br>';
                    foreach ($oldSlots as $slots) {
                        $slots->delete();
                    }
                    Log::channel('allocations')->error($departure['callsign'].' has parked at an incorrect bay at '.$departure['airport']);

                    if (isset($newlyOccupiedBays[$departure['bay_id']])) {
                        AssignmentLog::record($departure['airport'], $departure['callsign'], 'parked_wrong_bay', 'Parked on Bay '.$departure['bay_name'].' instead of its planned bay', [
                            'bay' => $departure['bay_name'],
                        ], $departure['cid']);
                    }
                }

            } else {

                // Bay Aircraft is parked at has planned aircraft in the database
                echo 'Planned Slots Exist on '.$departure['bay_name'].' where '.$departure['callsign'].' has spawned/parked <br>';

                foreach ($futureSlots as $slot) {

                    if ($slot['callsign'] == $departure['callsign_id']) {
                        echo ' - Aircraft is parked on the correct bay! <br> ';

                        Log::channel('allocations')->error($departure['callsign'].' parked correctly  at '.$departure['airport'].'! Fuck yeah');

                        $slot->status = 'OCCUPIED';
                        $slot->save();

                        AssignmentLog::record($departure['airport'], $departure['callsign'], 'parked', 'Parked on assigned Bay '.$departure['bay_name'], [
                            'bay' => $departure['bay_name'],
                        ], $departure['cid']);
                    } else {
                        echo ' - Aircraft has caused a conflict with an arrival aircraft! Add to be checked in 4 Minutes <br> ';
                        $data[] = $slot;
                        $bay = BayConflicts::updateorCreate(['bay' => $slot['bay'], 'callsign' => $slot['callsign']]);

                        $displacedFlight = $slot->FlightInfo;
                        if ($displacedFlight !== null) {
                            AssignmentLog::record($departure['airport'], $displacedFlight->callsign, 'conflict_detected', 'Bay conflict - '.$departure['callsign'].' parked on planned Bay '.$departure['bay_name'], [
                                'parked_callsign' => $departure['callsign'], 'bay' => $departure['bay_name'],
                            ], $displacedFlight->cid);
                        }

                        if (isset($newlyOccupiedBays[$departure['bay_id']])) {
                            AssignmentLog::record($departure['airport'], $departure['callsign'], 'parked_bay_conflict', 'Parked on Bay '.$departure['bay_name'].', conflicting with planned arrival '.($displacedFlight->callsign ?? 'unknown'), [
                                'bay' => $departure['bay_name'], 'displaced_callsign' => $displacedFlight->callsign ?? null,
                            ], $departure['cid']);
                        }
                    }
                }
            }
            // Search through all
        }

        // dd($data);

        // Loop through the reassignment aircraft. Waits for min 4 mins before checking
        // - Does conflict still exist (e.g. is bay occupied) - Yes, reassign | No, delete entry and continue.
        // - Set assigned bay to null, and

        // - Aircraft within 5NM of the airport skip the wait so the bay is resolved before they arrive
        $conflicts = BayConflicts::where(function ($q) {
            $q->where('created_at', '<=', now()->subMinutes(4))
                ->orWhereHas('FlightInfo', function ($f) {
                    $f->where('distance', '<=', self::IMMEDIATE_REASSIGN_RADIUS_NM);
                });
        })->with('SlotInfo')->with('FlightInfo')->get();
        $info2 = [];
        foreach ($conflicts as $conflict) {

            // dd($conflict);

            // Find all entries which are not the same as the Aircraft on the ground
            $conflict_bay = BayAllocations::where('status', 'PLANNED')
                ->where('bay', $conflict->bay)
                ->with('FlightInfo')
                ->first();

            // Conflict no longer exists (slot cleared, or the flight has gone) - remove it so it isn't checked forever
            if ($conflict_bay === null || $conflict_bay->FlightInfo === null) {
                $conflict->delete();

                continue;
            }

            // Loop through each conflict
            if ($conflict_bay !== null) {

                // Time to generate the $cs variable for the assignment Script
                $info2[$conflict_bay->FlightInfo->callsign] = [
                    'cs' => $conflict_bay->FlightInfo->callsign,
                    'cs_id' => $conflict_bay->FlightInfo->id,
                    'dep' => $conflict_bay->FlightInfo->dep, // so the real-world bay is still considered on reassignment
                    'arr' => $conflict_bay->FlightInfo->arr,
                    'ac' => $conflict_bay->FlightInfo->ac,
                    'elt' => $conflict_bay->FlightInfo->elt,
                    'eibt' => $conflict_bay->FlightInfo->eibt,
                    'OLD_BAY' => $conflict_bay->BayInfo->bay,
                    'ac_model' => $conflict_bay->FlightInfo,
                ];
            }
        }

        // dd($info2);
        echo '<br><br>';

        foreach ($info2 as $reschedule) {
            // dd($reschedule);

            // Find all potential bay conflicts - Change each bay to unscheduled, and then delete the slot & conflict.
            $slots = BayAllocations::where('callsign', $reschedule['cs_id'])->get();
            foreach ($slots as $slot) {
                // Delete the BayAllocations table
                $slot->delete();

                // Delete the BayConflicts Entry
                $conflict = BayConflicts::where('bay', $slot['bay'])->first();
                $conflict?->delete();
            }

            // Assign a bay to the Aircraft--\
            echo '4 Minutes has elapsed. Reassigning ENR Aircraft '.$reschedule['cs'].' new bay';

            $bay = $this->assignBay($reschedule, $aircraftJSON, 2, $discordChannel);
            // dd($bay);

            // dd($info2);
        }

        // ########### 4. Generate New Slots for Aircraft that are yet to have one

        $assignedBays = [];

        foreach ($unscheduledArrivals as $cs) {
            // Assign a bay to the Aircraft
            $bay = $this->assignBay($cs, $aircraftJSON, 1, $discordChannel);

            // If assigning fails, skip and continue loop
            if ($bay === null) {
                Log::channel('bays')->error("Failed to assign bay for {$cs['cs']}({$cs['ac']}) at {$cs['arr']} — skipping");

                continue;
            }

            $assignedBays[] = [
                'cs' => $cs,
                'id' => $bay];
        }

        // ########### 5.

        // ## END OF THE JOB - THIS IS WHERE END DATA LIVES BITCHES
        // dd($bayChecker);
        // dd($occupiedBays);
        // dd($unscheduledArrivals);
    }

    // ##########################
    // PRIVATE FUNCTIONS - YOLO AND HOPE FOR A PRAYER BOIS THIS STUFF IS CONFUSING
    // ##########################

    // Assign a bay to aircraft (Either Reassign or Initial)
    private function selectBay($cs, $aircraftJSON, $discordChannel)
    {
        // ###### TO BE REWRITTEN
        // Needs to prioritise all Company Specific Bays over Non-Specific.
        // E.g. Priority 5 JST Bay trumps Priority 1 NULL Bay.

        // Need to also ensure that the system doesn't give a stupid bay before

        $callsign = is_array($cs) ? ($cs['cs'] ?? null) : $cs;
        $info = $callsign !== null ? Flights::where('callsign', $callsign)->first() : null;

        if ($info === null) {
            return null;
        }

        $operator = substr($info->callsign, 0, 3); // Cuts off the Callsign
        $acType = strtoupper((string) $info->ac);
        $isFreight = in_array($acType, $this->freightOnlyTypes, true) || Airline::isFreightCallsign($info->callsign);

        // Index the AC so we know which priority group it belongs to.
        $aircraftIndex = null;
        foreach ($aircraftJSON as $index => $types) {
            if (in_array($info->ac, $types, true)) {
                $aircraftIndex = $index;
                break;
            }
        }

        if ($aircraftIndex === null) {
            Log::channel('aircraft')->error($info->ac.' type does not exist');
            MissingAircraftType::recordMiss($acType);
            AssignmentLog::record($info->arr, $info->callsign, 'unknown_aircraft_type', 'Unknown aircraft type: '.$info->ac, ['ac' => $info->ac], $info->cid);
            $discord = app(DiscordClient::class);
            try {
                $discord->sendMessage(config('services.discord.'.env('APP_ENV').'.ac_errors'), "Aircraft ICAO Missing | {$info->ac} missing from Aircraft.json file");
            } catch (\Exception $e) {
                // if discord fails, log the error, but don't kill the whole job
                Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
            }

            // Fall back to treating the unknown type like a B738 for bay-matching purposes.
            $ac = 'B738';
            foreach ($aircraftJSON as $index => $types) {
                if (in_array($ac, $types, true)) {
                    $aircraftIndex = $index;
                    break;
                }
            }
        } else {
            $ac = $info->ac;
        }

        $allowedGroups = array_slice($aircraftJSON, $aircraftIndex ?? 0);
        $allowedTypes = array_values(array_unique(array_merge(...$allowedGroups)));

        // Pilot requested bays (dashboard) - tried in the pilot's order, ahead of the real-world bay
        $requestedBay = $this->requestedBay($info, $allowedTypes);
        if ($requestedBay !== null) {
            return $requestedBay;
        }

        // ## - Preferred Bay Assignment Check can go Here - Pulls data every hour from FLIGHTAWARE API

        // Grab Live Bay Assignment - only when the IRL flight flew the same route. The same callsign can be a different
        // flight IRL (e.g. network QFA204 ML-SY vs IRL QFA204 into the international terminal). Rows without a
        // departure can't be checked, so they are never used.
        $live_bay = empty($cs['dep']) ? null : FlightLiveBays::where('callsign', $cs['cs'])
            ->where('airport', $cs['arr'])
            ->where('departure', strtoupper($cs['dep']))
            ->with('bayInfo')
            ->first();

        if ($live_bay !== null && $live_bay->scheduled_bay !== null && $live_bay->bayInfo !== null) {
            $irlBay = $live_bay->bayInfo;

            // Check if the IRL Bay Assignment is available - If so, select it
            if ($irlBay->status == null && $irlBay->callsign == null) {

                // The network aircraft may not be the same type flown IRL - make sure it actually fits the bay
                if ($this->bayFitsAircraft($irlBay, $allowedTypes)) {
                    AssignmentLog::record($info->arr, $info->callsign, 'live_bay_match', 'Matched to live (FlightAware) bay '.$irlBay->bay, [
                        'live_bay' => $live_bay->toArray(),
                        'selected_bay' => $irlBay->toArray(),
                    ], $info->cid);

                    return $irlBay;
                }

                Log::channel('bays')->warning("IRL bay {$irlBay->bay} at {$irlBay->airport} for {$cs['cs']} cannot fit a {$ac} - falling back to normal allocation");
            }
        }

        // IRL gate covering several stands (e.g. YBSU gate "2") - take the best free stand behind it that fits,
        // ranked the same way as normal allocation (priority, size, operator)
        if ($live_bay !== null && $live_bay->isGateMatch()) {
            $gateBays = $live_bay->gateBays()
                ->filter(fn ($bay) => $bay->status == null && $bay->callsign == null && $this->bayFitsAircraft($bay, $allowedTypes));

            if ($gateBays->isNotEmpty()) {
                $gateCandidates = $this->bestMatchingBays($gateBays, $allowedGroups, $operator);
                $selectedGateBay = $gateCandidates->random();

                AssignmentLog::record($info->arr, $info->callsign, 'live_bay_match', 'Matched to a stand behind live gate '.$live_bay->gate.' ('.$selectedGateBay->bay.')', [
                    'live_bay' => $live_bay->toArray(),
                    'candidates' => $gateCandidates->map->only(['id', 'bay', 'aircraft', 'operators', 'priority'])->all(),
                    'selected_bay' => $selectedGateBay->only(['id', 'bay', 'aircraft', 'operators', 'priority']),
                ], $info->cid);

                return $selectedGateBay;
            }

            Log::channel('bays')->warning("No free stand behind IRL gate {$live_bay->gate} at {$live_bay->airport} fits {$cs['cs']} ({$ac}) - falling back to normal allocation");
        }

        // #### - AIRCRAFT CASE EXPRESSION --- This is the super restrictive function (Always )

        $aircraftPriorityParts = [];

        foreach ($allowedTypes as $i => $type) {
            $aircraftPriorityParts[] =
                "IF(FIND_IN_SET('$type', REPLACE(aircraft, '/', ',')) > 0, $i, -1)";
        }

        $aircraftPrioritySql = 'GREATEST('.implode(', ', $aircraftPriorityParts).')';

        // Try the strict match first, then progressively relax the operator
        // restriction and finally the pax_type restriction so a momentarily
        // exhausted bay pool doesn't leave us with zero candidates.
        $relaxationLevels = [
            ['operator' => true, 'pax' => true],
            ['operator' => false, 'pax' => true],
            ['operator' => false, 'pax' => false],
        ];

        $availableBays = collect();

        foreach ($relaxationLevels as $level) {
            $availableBays = $this->buildBayQuery(
                $info, $allowedTypes, $aircraftPrioritySql, $operator, $isFreight,
                $level['operator'], $level['pax']
            )->get();

            if ($availableBays->isNotEmpty()) {
                if (! $level['operator'] || ! $level['pax']) {
                    Log::channel('bays')->warning(
                        "selectBay() relaxed matching for {$cs['cs']} ({$acType}) at {$info->arr} - "
                        .'operator='.($level['operator'] ? 'strict' : 'any')
                        .', pax_type='.($level['pax'] ? 'strict' : 'any')
                    );
                }

                break;
            }
        }

        if ($availableBays->isEmpty()) {
            Log::channel('bays')->error("selectBay() found no eligible bay for {$cs['cs']} ({$acType}) at {$info->arr} - no bays match even after relaxing operator/pax_type restrictions");

            AssignmentLog::record($info->arr, $info->callsign, 'no_bay_available', 'No eligible bay found', [
                'aircraft' => $acType, 'is_freight' => $isFreight, 'allowed_types' => $allowedTypes,
            ], $info->cid);

            return null;
        }

        if (! app()->runningUnitTests()) {
            echo 'Available bays for '.$cs['cs'].'<br>';
            echo $availableBays.'<br><br><br>';
        }

        // Randomise only between the bays tied for the best match, so it isn't always the same bay over time
        // without sending aircraft to a worse bay (e.g. another airline's terminal) while better ones are free.
        $candidates = $this->bestMatchingBays($availableBays, $allowedGroups, $operator);
        $selectedBay = $candidates->random();

        // The raw picture behind the pick - every eligible bay considered (SQL-ranked), the subset tied for
        // best match the random pick was actually made from, which relaxation level it took to get a match,
        // and which one ultimately got chosen.
        AssignmentLog::record($info->arr, $info->callsign, 'candidates', 'Candidates considered, selected Bay '.$selectedBay->bay, [
            'relaxed_operator' => ! $level['operator'],
            'relaxed_pax_type' => ! $level['pax'],
            'eligible_bays' => $availableBays->map->only(['id', 'bay', 'aircraft', 'operators', 'pax_type', 'priority'])->all(),
            'candidates' => $candidates->map->only(['id', 'bay', 'aircraft', 'operators', 'pax_type', 'priority'])->all(),
            'selected_bay' => $selectedBay->only(['id', 'bay', 'aircraft', 'operators', 'pax_type', 'priority']),
        ], $info->cid);

        return $selectedBay;
    }

    // First bay the pilot requested on their dashboard that is free and fits the aircraft, or null to carry on
    // with normal allocation. Bays requested for a different callsign/arrival (refile, new flight) are never used.
    private function requestedBay(Flights $info, array $allowedTypes): ?Bays
    {
        $requests = BayRequest::forFlight($info)->with('bay')->get();

        if ($requests->isEmpty()) {
            return null;
        }

        $skipped = [];
        foreach ($requests as $request) {
            $bay = $request->bay;

            if ($bay === null || $bay->airport !== $info->arr) {
                continue;
            }

            if ($bay->status !== null || $bay->callsign !== null) {
                $skipped[] = ['position' => $request->position, 'bay' => $bay->bay, 'reason' => $bay->status === 2 ? 'occupied' : 'reserved'];

                continue;
            }

            if (! $this->bayFitsAircraft($bay, $allowedTypes)) {
                $skipped[] = ['position' => $request->position, 'bay' => $bay->bay, 'reason' => 'does_not_fit'];

                continue;
            }

            AssignmentLog::record($info->arr, $info->callsign, 'requested_bay_match', 'Matched to pilot requested bay '.$bay->bay.' (choice '.$request->position.')', [
                'position' => $request->position,
                'source' => $request->source, // dashboard or radar
                'skipped' => $skipped,
                'selected_bay' => $bay->only(['id', 'bay', 'aircraft', 'operators', 'pax_type', 'priority']),
            ], $info->cid);

            return $bay;
        }

        AssignmentLog::record($info->arr, $info->callsign, 'requested_bay_unavailable', 'None of the pilot requested bays are available - using normal allocation', [
            'source' => $requests->first()->source,
            'skipped' => $skipped,
        ], $info->cid);

        return null;
    }

    // Bays tied for the best rank, using the same order as buildBayQuery():
    //  1. Operator - the airline's own bays, then open bays (no operators), then other airlines' bays opened via "*"
    //     (so RCL goes to its own priority 5 bays before a priority 1 VOZ bay that's only open to it via "*")
    //  2. Bay priority (lowest first)
    //  3. Aircraft size - how close the bay's size group is to the aircraft's
    private function bestMatchingBays($availableBays, array $allowedGroups, string $operator)
    {
        // Size group offset for each allowed type (0 = the aircraft's own group)
        $typeGroup = [];
        foreach (array_values($allowedGroups) as $offset => $types) {
            foreach ($types as $type) {
                $typeGroup[strtoupper($type)] ??= $offset;
            }
        }

        $rank = function ($bay) use ($typeGroup, $operator) {
            $sizes = [];
            foreach (explode('/', (string) $bay->aircraft) as $type) {
                $type = strtoupper(trim($type));
                if (isset($typeGroup[$type])) {
                    $sizes[] = $typeGroup[$type];
                }
            }

            $operators = $bay->operators === null ? null : array_map('trim', explode(',', $bay->operators));
            $operatorRank = $operators === null ? 1 : (in_array($operator, $operators, true) ? 0 : 2);

            return [$operatorRank, (int) $bay->priority, $sizes ? min($sizes) : PHP_INT_MAX];
        };

        $ranked = $availableBays->map(fn ($bay) => ['bay' => $bay, 'rank' => $rank($bay)]);
        $best = $ranked->pluck('rank')->sort()->first();

        return $ranked->filter(fn ($row) => $row['rank'] === $best)->pluck('bay')->values();
    }

    // Checks a bay can accept the aircraft - same rule as buildBayQuery(): one of the
    // bay's listed aircraft types must be in the aircraft's allowed (same or larger) groups.
    private function bayFitsAircraft($bay, array $allowedTypes): bool
    {
        return AircraftSizes::bayFits($bay->aircraft, $allowedTypes);
    }

    // Builds the eligible-bay query. $enforceOperator/$enforcePax control whether
    // the operator whitelist / pax_type match are applied, so selectBay() can
    // relax them in stages when the strict match returns nothing.
    private function buildBayQuery($info, $allowedTypes, $aircraftPrioritySql, $operator, $isFreight, $enforceOperator, $enforcePax)
    {
        return Bays::where('airport', $info->arr)
            ->whereNull('callsign')

            ->when($isFreight, function ($q) use ($enforcePax) {
                $q->when($enforcePax, function ($q2) {
                    $q2->where('pax_type', 'FRT');
                });
            }, function ($q) use ($info, $enforcePax) {
                $q->when($enforcePax, function ($q2) use ($info) {
                    $q2->whereRaw('(pax_type = ? OR pax_type IS NULL)', [$info->type]);
                });

                $q->where(function ($q2) {
                    $q2->whereNull('pax_type')->orWhere('pax_type', '!=', 'FRT');
                });
            })

            // Only bays the aircraft fits
            ->where(function ($q) use ($allowedTypes) {
                foreach ($allowedTypes as $type) {
                    $q->orWhereRaw(
                        "aircraft REGEXP CONCAT('(^|/)', ?, '(/|$)')",
                        [$type]
                    );
                }
            })

            ->when($enforceOperator, function ($q) use ($operator) {
                $q->where(function ($q2) use ($operator) {
                    $q2->whereRaw("FIND_IN_SET(?, REPLACE(operators, ' ', ''))", [$operator])
                        ->orWhereNull('operators')
                        // A "*" in the operator list opens the bay to any operator
                        ->orWhereRaw("FIND_IN_SET('*', REPLACE(operators, ' ', ''))");
                });
            })

            // 1. Operator - the airline's own bays, then open bays, then other airlines' bays only open via "*"
            ->orderByRaw("
                    CASE
                        WHEN FIND_IN_SET(?, REPLACE(operators, ' ', '')) > 0 THEN 1
                        WHEN operators IS NULL THEN 2
                        ELSE 3
                    END
                ", [$operator])

            // 2. Bay priority (1 = most preferred)
            ->orderBy('priority', 'asc')

            // 3. Aircraft size - closest to the aircraft first
            ->orderByRaw($aircraftPrioritySql)

            ->orderByRaw('RAND()');
    }

    private function assignBay($cs, $aircraftJSON, $initial, $discordChannel)
    {

        $info = collect($cs);

        // dd($cs);

        // dd($info['eibt']);

        try {
            $value = $this->selectBay($cs, $aircraftJSON, $discordChannel);

            // dd($value);

            if ($value === null) {
                return null;
            }

            // EIBT is cleared once an aircraft lands or refiles, which is common by the time a conflict
            // reassignment runs. The aircraft is effectively arriving now, so use the current time.
            $eibt = $info['eibt'] ?? Carbon::now('UTC');
            $info['eibt'] = $eibt;

            // Turnaround is based on the flight type (DOM/INTL), counted from when the aircraft blocks in
            $eobt = $this->bayTimeCalcs($info['ac_model']->type ?? null, $eibt);
            $core = $this->bayCore($value->bay);

            // Find all bays to block off
            $findCoreBays = Bays::where('airport', $info['arr'])
                ->whereRaw(
                    'bay REGEXP ?',
                    ['^'.$core.'(?!\\d)([A-Z])?$']
                )->get();

            // dd($findCoreBays);

            // Scehdule each bay as blocked
            foreach ($findCoreBays as $bayID) {
                $newBay = BayAllocations::create([
                    'airport' => $bayID['airport'],
                    'bay' => $bayID['id'],
                    'bay_core' => $core,
                    'callsign' => $info['cs_id'],
                    'status' => 'PLANNED',
                    'eibt' => $info['eibt'],
                    'eobt' => $eobt,
                ]);

                $markBay = Bays::where('id', $bayID->id)->first();

                $markBay->status = 1;
                $markBay->callsign = $info['cs'];
                $markBay->save();
            }

            // Record Scheduled Bay in Flights Table
            if ($initial == 1) {
                // ### - Initial Bay Assignment
                // Update scheduled_bay to the assigned bay
                $aircraftBay = Flights::find($info['cs_id']);
                $aircraftBay->scheduled_bay = $value->id;
                $aircraftBay->save();

                // Send Discord Embed Message
                $discord = app(DiscordClient::class);
                try {
                    $discord->sendMessageWithEmbed($discordChannel, 'Bay Assigned | '.$info['cs'].', '.$info['ac'], ' '.$value->bay.' inbound '.$info['arr']."\n\nEIBT ".Carbon::parse($info['eibt'])->format('Hi').'z', '27F58B');
                } catch (\Exception $e) {
                    // if discord fails, log the error, but don't kill the whole job
                    Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
                }

                // Hoppie CPDLC Message
                $version = 1;
                $flight = $aircraftBay->callsign;
                $cid = $aircraftBay->cid;
                $dep = $aircraftBay->dep;
                $arr = $aircraftBay->arr;
                $bayType = $value->pax_type;
                $arrBay = $value->display_name;
                $telex = $this->HoppieFunction($version, $flight, $cid, $dep, $arr, $bayType, $arrBay, $discordChannel);

                AssignmentLog::record($info['arr'], $info['cs'], 'assigned', 'Assigned Bay '.$value->bay, [
                    'bay' => $value->only(['id', 'bay', 'aircraft', 'operators', 'pax_type', 'priority']),
                    'eibt' => Carbon::parse($info['eibt'])->toIso8601String(),
                    'eobt' => $eobt->toIso8601String(),
                ], $cid);

            } elseif ($initial == 2) {
                // Update scheduled_bay to the assigned bay
                $aircraftBay = Flights::find($info['cs_id']);
                $aircraftBay->scheduled_bay = $value->id;
                $aircraftBay->save();

                // Send Discord Embed Message
                $discord = app(DiscordClient::class);
                try {
                    $discord->sendMessageWithEmbed($discordChannel, 'Bay Re-Assignment | '.$info['cs'].', '.$info['ac'], ' Bay '.$info['OLD_BAY'].' now occupied. Reassigning ACFT '.$value->bay.' inbound '.$bayID['airport']."\n\nEIBT ".Carbon::parse($info['eibt'])->format('Hi').'z', 'fca503');
                } catch (\Exception $e) {
                    // if discord fails, log the error, but don't kill the whole job
                    Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
                }

                // Hoppie CPDLC Message
                $version = 2;
                $flight = $aircraftBay->callsign;
                $cid = $aircraftBay->cid;
                $dep = $aircraftBay->dep;
                $arr = $aircraftBay->arr;
                $bayType = $value->pax_type;
                $arrBay = $value->display_name;
                $telex = $this->HoppieFunction($version, $flight, $cid, $dep, $arr, $bayType, $arrBay, $discordChannel);

                AssignmentLog::record($info['arr'], $info['cs'], 'reassigned', 'Reassigned from Bay '.$info['OLD_BAY'].' to Bay '.$value->bay, [
                    'old_bay' => $info['OLD_BAY'],
                    'new_bay' => $value->only(['id', 'bay', 'aircraft', 'operators', 'pax_type', 'priority']),
                    'eibt' => Carbon::parse($info['eibt'])->toIso8601String(),
                    'eobt' => $eobt->toIso8601String(),
                ], $cid);
            }

            return $value;
        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage();
            Log::channel('bays')->error("assignBay() failed for {$info['cs']}: {$errorMessage}");

            AssignmentLog::record($info['arr'] ?? 'UNKNOWN', $info['cs'] ?? 'UNKNOWN', 'assignment_failed', 'Assignment failed: '.$errorMessage, [
                'error' => $errorMessage,
                'initial' => $initial,
            ], optional($info['ac_model'] ?? null)->cid);

            $discord = app(DiscordClient::class);
            try {
                $discord->sendMessage(config('services.discord.'.env('APP_ENV').'.bay_errors'), "Bay Assignment Failed | assignBay() failed for {$info['cs']} - {$errorMessage}: \n > {$info['ac_model']}");
            } catch (\Exception $e) {
                // if discord fails, log the error, but don't kill the whole job
                Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
            }

            return null; // <-- This prevents the outer loop from crashing
        }
    }

    private function HoppieFunction($version, $flight, $cid, $dep, $arr, $bayType, $arrBay, $discordChannel)
    {
        // Those on the CPDLC Message
        $testers = [
            1342084, // Joshua
            1291605, // AJ
            1695019, // David
            1487719,  // Max
            1596254, // Jamie
            1750979, // Kyle
            1363418, // Corey
            1686135, // Alex B
            1697954, // Alex D
            1569950, // Nikola
            1773586, // Cruize
            1638887, // Max
            1252312, // Ben C
        ];

        $cid = (int) $cid;

        // Nobody's choice is known, so nobody is messaged who might have turned it off
        if (OzSystemsClient::connected() && ! app(Members::class)->available()) {
            AssignmentLog::record($arr, $flight, 'hoppie', 'Hoppie message skipped - accounts are not available from OzSystems', ['version' => $version], $cid);

            return null;
        }

        if (User::find($cid)?->setting('hoppie_usage', 1) === 0) {
            // User preference section exists and it is set as do not do...
            echo 'Cancel Hoppie Message - User has it disabled';

            AssignmentLog::record($arr, $flight, 'hoppie', 'Hoppie message skipped - user has it disabled', ['version' => $version], $cid);

            return null;
        }

        $hoppie = app(HoppieClient::class);

        $send_message = false;
        $arrival = Airports::where('icao', $arr)->first();

        $outcome = 'skipped_non_production';
        $sent = null;

        // Default for every path that doesn't actually send - only build the real CPDLC
        // text below, right before it's handed to sendTelex(), so nothing gets crafted
        // (and logged) for a message that was never going out.
        $Uplink = 'Not connected to Hoppie';

        // Only run the check on Production with an Active Airport
        if (env('APP_ENV') == 'production') {
            Log::channel('hoppie')->error('Attempting Hoppie Message for Flight '.$flight);

            if ($hoppie->isConnected($flight)) {
                if ($arrival->status == 'testing') {
                    Log::channel('hoppie')->error($flight.' connected to the Hoppie Network & airport is in tester mode.');

                    // Messages to send during testing mode - Only those who are in the testing list
                    if (in_array($cid, $testers, true)) {
                        $send_message = true;
                        Log::channel('hoppie')->error($flight.' CID in tester list - Send it off!');
                    } else {
                        $send_message = false;
                        $outcome = 'blocked_testing_mode';
                        Log::channel('hoppie')->error($flight.' CID not in the tester list.');
                    }
                } else {
                    Log::channel('hoppie')->error($flight.' connected to the Hoppie Network in normal mode - Send the Message!');
                    // Messages to send during normal operation mode - Anyone connected
                    $send_message = true;
                }

                if ($send_message == true) {
                    $Uplink = $this->BuildCPDLCMessage($version, $flight, $dep, $arr, $bayType, $arrBay, $cid);

                    // Uplink is sent from the OzBays Hoppie station
                    $sent = $hoppie->sendTelex($flight, $Uplink);
                    $outcome = $sent ? 'sent' : 'send_failed';
                    Log::channel('hoppie')->error($flight.($sent ? ' message sent from ' : ' message failed from ').$hoppie->callsign());

                    $discord = app(DiscordClient::class);
                    try {
                        $discord->sendMessageWithEmbed($discordChannel, $flight.' | CPDLC UPLINK', $Uplink, '808080');
                    } catch (\Exception $e) {
                        // if discord fails, log the error, but don't kill the whole job
                        Log::channel('bays')->error("Failed to send Discord message: " . $e->getMessage());
                    }
                }
            } else {
                $outcome = 'not_connected';
                Log::channel('hoppie')->error($flight.' not connected to Hoppie Network. Exiting.');
            }
        } else {
            echo '- Not on the Production Server: Skipping Hoppie Message';
        }

        AssignmentLog::record($arr, $flight, 'hoppie', 'Hoppie message: '.$outcome, [
            'version' => $version, 'message' => $Uplink, 'outcome' => $outcome, 'sent' => $sent,
        ], $cid);

        return $Uplink;

    }

    private function BuildCPDLCMessage($version, $flight, $dep, $arr, $bayType, $arrBay, $cid): string
    {
        // Bay's Type (DOM/INTL etc) goes in front when the bay has one - e.g. "INTL, I8" or "Maroomba 1 (MB1)"
        $arrBayText = $bayType ? "{$bayType}, {$arrBay}" : $arrBay;

if ($version == 1) {
$messageLines = [
"{$arr} ARRIVAL INFO
{$flight}, {$dep}-{$arr}
ASSIGNED BAY: {$arrBayText}
IF UNABLE ADVISE GND WITH ALTN BAY REQ ON FIRST CTC
AUTO BAY ASSIGNMENT SENT FROM OZBAYS.XYZ"
];
} elseif ($version == 2) {
$messageLines = [
"{$arr} ARRIVAL UPDATE
ASSIGNED BAY: {$arrBayText}
IF UNABLE ADVISE GND WITH ALTN BAY REQ ON FIRST CTC
BAY CHANGED DUE OTHER AC ON ORIG ASSIGNED BAY",
];
}

        return implode("\n", $messageLines);
    }

    private function bayTimeCalcs($type, $from = null)
    {
        $from = $from !== null ? Carbon::parse($from) : Carbon::now();

        if ($type == 'INTL' || $type == null) {
            $eobt = $from->copy()->addMinutes(60);
        } else {
            $eobt = $from->copy()->addMinutes(45);
        }

        return $eobt;
    }

    // Arrival has stopped at a bay - record it on the flight log FlightData made when it landed, along with the
    // bay OzBays had assigned. Only the first bay it stops at is kept, so a later reposition doesn't overwrite it.
    private function recordParkedBay(Flights $ac, Bays $bay, string $airport): void
    {
        if ($ac->landed_at === null || $ac->arr !== $airport) {
            return;
        }

        $log = FlightLogs::where('user_id', $ac->cid)
            ->where('callsign', $ac->callsign)
            ->where('arrival', $airport)
            ->whereNull('parked_bay')
            ->where('created_at', '>=', $ac->landed_at->copy()->subMinutes(5))
            ->latest('id')
            ->first();

        if ($log === null) {
            return;
        }

        $log->parked_bay = $bay->bay;
        $log->assigned_bay ??= $ac->mapBay?->bay;
        $log->save();
    }

    private function bayCore(string $bay): string
    {
        preg_match('/^[A-Za-z]*\d+/', $bay, $m);

        return $m[0];
    }

    private function airportDistance($lat, $lon, $airports)
    {
        $distances = [];
        $state = app(AirportFlightState::class);
        foreach ($airports as $icao => $airport) {
            $distances[$icao] = $state->distanceNm($lat, $lon, $airport->lat, $airport->lon);
        }
        asort($distances);
        $closestDistance = reset($distances);
        $distances['ICAO'] = $closestDistance !== false && $closestDistance < AirportFlightState::LOCAL_AIRPORT_RADIUS_NM
            ? key($distances)
            : null;

        return $distances;
    }

    private function BayDistanceChecker(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        return app(AirportFlightState::class)->distanceMeters($lat1, $lon1, $lat2, $lon2);
    }
}
