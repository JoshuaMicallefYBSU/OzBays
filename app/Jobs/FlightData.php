<?php

namespace App\Jobs;

use App\Models\Airports;
use App\Models\AssignmentLog;
use App\Models\BayAllocations;
use App\Models\BayConflicts;
use App\Models\BayRequest;
use App\Models\Bays;
use App\Models\FlightLogs;
use App\Models\Flights;
use App\Services\AirportFlightState;
use App\Services\AirportLocations;
use App\Services\ErrorReporter;
use App\Services\VATSIMClient;
use Carbon\Carbon;
use Exception;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class FlightData implements ShouldQueue
{
    use Queueable;

    public $timeout = 55;

    public $tries = 1;

    // VATSIM ATC position suffixes counted towards an airport's "active controllers" stat.
    // CTR (en-route centre) and anything else (ATIS, OBS, FSS) is deliberately excluded - only
    // positions actually working this airport's terminal area count.
    private const CONTROLLER_POSITIONS = ['DEL', 'GND', 'TWR', 'APP', 'DEP'];

    // Tracked flights by callsign, reloaded on every update
    private Collection $tracked;

    /**
     * Create a new job instance.
     */
    public function __construct(private ?VATSIMClient $vatsimClient = null)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (config('app.debug')) {
            $this->update();
        } else {
            for ($i = 0; $i < 4; $i++) {

                // One failed update (e.g. the VATSIM feed timing out) shouldn't lose the rest of the minute
                try {
                    $this->update();
                } catch (Throwable $e) {
                    report($e);
                }

                // Stop overlapping even if scheduler retries
                if ($i < 3) {
                    sleep(15);
                }
            }
        }

    }

    public function update(): void
    {
        $vatsimData = $this->vatsimClient ?? app(VATSIMClient::class);
        $data = $vatsimData->getVATSIMData();

        // A failed or malformed feed would mark every flight offline, and 6 minutes later delete them and release
        // their bays. Skip this update instead and try again on the next one.
        if (! is_object($data) || ! isset($data->pilots) || ! is_array($data->pilots)) {
            Log::warning('FlightData: VATSIM feed missing or malformed - skipping this update');
            app(ErrorReporter::class)->send('[OzBays] VATSIM Feed Failed', 'The VATSIM feed is missing or malformed - flights are not being updated.');

            return;
        }

        $pilots = $data->pilots;
        $controllers = $data->controllers ?? [];
        $state = app(AirportFlightState::class);

        // Bay Allocation Airports - Only These Flights get filtered
        $airports = Airports::whereIn('status', ['active', 'testing'])->get()->keyBy('icao');

        // dd($airports);

        $stats = [];
        $arrivalAircraft = array_fill_keys($airports->keys()->toArray(), []);

        $OnGround = [];
        $landingCalcs = [];

        foreach ($airports as $airport) {
            $stats[$airport->icao] = [
                'ground' => 0,
                // stats_ground split into arrived here vs everything else (departing, or no
                // flight plan at all - lumped together since neither is "an arrival").
                'ground_arrivals' => 0,
                'ground_departures' => 0,
                'inbound' => 0,
                // Of 'inbound', how many are within 200NM and already have a bay assigned.
                'inbound_bay_assigned' => 0,
                // Unique positions currently staffed for this airport's terminal area,
                // keyed by callsign so the same controller isn't double counted on a reconnect.
                'controllers' => [],
                // Raw position (DEL/GND/TWR/APP/DEP) => online, for the homepage badges.
                'positions' => [],
            ];
        }

        // Active ATC positions at OzBays airports - matched on each airport's VATSIM facility
        // code (e.g. "ML" for Melbourne, set per-airport via controller_prefix), not its ICAO -
        // terminal area controllers use facility codes like "SY_GND" or "ML-S_APP", not "YSSY_GND".
        // A callsign's facility is everything before the first "_", minus any "-SECTOR" suffix, so
        // "ML-S_APP" resolves to "ML" while "SML_APP" stays "SML" and correctly fails to match.
        $prefixToIcao = $airports->filter(fn (Airports $airport) => $airport->controller_prefix !== null)
            ->mapWithKeys(fn (Airports $airport) => [strtoupper($airport->controller_prefix) => $airport->icao]);

        foreach ($controllers as $controller) {
            $segments = explode('_', $controller->callsign ?? '');
            if (count($segments) < 2) {
                continue;
            }

            $position = strtoupper(end($segments));
            $facility = strtoupper(explode('-', $segments[0])[0]);

            if (in_array($position, self::CONTROLLER_POSITIONS, true) && $prefixToIcao->has($facility)) {
                $icao = $prefixToIcao->get($facility);
                $stats[$icao]['controllers'][$controller->callsign] = true;
                $stats[$icao]['positions'][$position] = true;
            }
        }

        // Callsigns currently parked on a bay, per airport
        $parked = Bays::whereIn('airport', $airports->keys())->where('status', 2)->whereNotNull('callsign')->get(['airport', 'callsign'])
            ->mapWithKeys(fn (Bays $bay) => [$bay->airport.'|'.$bay->callsign => true]);

        foreach ($pilots as $pilot) {

            $airportMatch = null;
            foreach ($airports as $icao => $airport) {
                $distance = $state->distanceNm(
                    $pilot->latitude,
                    $pilot->longitude,
                    $airport->lat,
                    $airport->lon
                );

                if ($distance < AirportFlightState::LOCAL_AIRPORT_RADIUS_NM) {
                    $airportMatch = $icao;
                    break;
                }
            }

            // Check if on ground
            $plan = data_get($pilot, 'flight_plan');
            $departure = $this->normaliseIcao(data_get($plan, 'departure'));
            $arrival = $this->normaliseIcao(data_get($plan, 'arrival'));
            $filedEtd = $state->filedEtd(data_get($plan, 'deptime'), Carbon::now('UTC'));

            if ($airportMatch && ! $state->isAirborne($pilot->groundspeed)) {
                $atGate = $parked->has($airportMatch.'|'.$pilot->callsign);
                $phase = $state->localPhase($pilot->groundspeed, $atGate);
                $OnGround[] = [
                    'callsign' => $pilot->callsign,
                    'cid' => $pilot->cid,
                    'hdg' => $pilot->heading,
                    'at_airport' => $airportMatch,
                    'dep' => $departure,
                    'arr' => $arrival,
                    'ac' => data_get($plan, 'aircraft_short') ?: null,
                    'lat' => $pilot->latitude,
                    'lon' => $pilot->longitude,
                    'speed' => $pilot->groundspeed,
                    'alt' => $pilot->altitude,
                    'status_id' => null,
                    'status' => $phase === 'taxiing' ? 'Taxiing' : ($phase === 'at_gate' ? 'Arrived' : 'On Ground'),
                    'phase' => $phase,
                    'filed_etd' => $filedEtd,
                    'online' => 1,
                ];
            }

            // dd($OnGround);

            // Check FP - Changes what is done
            if ($plan == null) {
                continue;
            }

            // Flight Scheduled at a ozBays Airport
            if ($arrival && $airports->has($arrival)) {

                // Calculate distance from Airport
                $arrivalAirport = $airports[$arrival];

                $distanceToArrival = $state->distanceNm(
                    $pilot->latitude,
                    $pilot->longitude,
                    $arrivalAirport->lat,
                    $arrivalAirport->lon
                );

                // Do not interest yourself in Aircraft > 1500NM from the Airport oh little one
                if ($distanceToArrival > 1500) {
                    continue;
                }

                // Calculate Landing and Block Time (Estimates)

                $estimates = null;
                if ($state->isAirborne($pilot->groundspeed)) {
                    $estimates = $state->arrivalEstimates($distanceToArrival, $pilot->groundspeed, $arrivalAirport->eibt_variable, $arrivalAirport->taxi_time, Carbon::now('UTC'));
                }

                // Status Calculation
                if (! $state->isAirborne($pilot->groundspeed) && $distanceToArrival > 2 && $pilot->altitude < 8500) {
                    $status = 'Departing another Airport';
                } elseif (! $state->isAirborne($pilot->groundspeed) && $distanceToArrival > 2) {
                    $status = 'Paused';
                } elseif (! $state->isAirborne($pilot->groundspeed) && $distanceToArrival <= 2) {
                    $status = 'Arrived';
                } elseif ($state->isAirborne($pilot->groundspeed) && $distanceToArrival >= 2 && $distanceToArrival < 200) {
                    $status = 'On Approach';
                } elseif ($state->isAirborne($pilot->groundspeed) && $distanceToArrival >= 200) {
                    $status = 'Inbound';
                } else {
                    $status = 'Unknown';
                }

                $type = str_starts_with($departure, 'Y') ? 'DOM' : 'INTL';

                // Collate the Data
                $arrivalAircraft[$arrival][] = [
                    'cid' => $pilot->cid,
                    'callsign' => $pilot->callsign,
                    'dep' => $departure,
                    'arr' => $arrival,
                    'ac' => data_get($plan, 'aircraft_short'),
                    'hdg' => $pilot->heading,
                    'type' => $type,
                    'lat' => $pilot->latitude,
                    'lon' => $pilot->longitude,
                    'speed' => $pilot->groundspeed,
                    'alt' => $pilot->altitude,
                    'distance' => round($distanceToArrival),
                    'status' => $status,
                    'filed_etd' => $filedEtd,
                    'elt' => $estimates['elt'] ?? null,
                    'eibt' => $estimates['eibt'] ?? null,
                    'landed' => ! $state->isAirborne($pilot->groundspeed) && $distanceToArrival <= AirportFlightState::LOCAL_AIRPORT_RADIUS_NM,
                ];
            }
        }

        // Callsigns seen in this feed - everything else is marked offline once the updates below are done.
        // (Marking every flight offline first left a window where BayAllocation saw no aircraft at all.)
        $seenCallsigns = [];

        // Every tracked flight by callsign, kept in step as the updates below create and delete them
        $this->tracked = Flights::orderByDesc('id')->get()->keyBy('callsign');

        // Update the Entries in the Database
        foreach ($OnGround as $aa) {
            $this->removeStaleCallsign($aa['cid'], $aa['callsign']);
            $seenCallsigns[] = $aa['callsign'];

            $existing = $this->tracked->get($aa['callsign']);
            $changedPlan = $existing && $this->changedPlan($existing, $aa['dep'], $aa['arr']);
            $payload = [
                'id' => $aa['cid'],
                'cid' => $aa['cid'],
                'hdg' => $aa['hdg'],
                'dep' => $aa['dep'],
                'arr' => $aa['arr'],
                'ac' => $aa['ac'],
                'lat' => $aa['lat'],
                'lon' => $aa['lon'],
                'speed' => $aa['speed'],
                'alt' => $aa['alt'],
                'status' => $aa['status'],
                'filed_etd' => $aa['filed_etd'],
                'online' => 1,
            ];
            if ($changedPlan) {
                $payload += $this->resetLifecyclePayload();
            } elseif ($aa['phase'] === 'taxiing' && $existing && $this->isDepartingFrom($existing, $aa)) {
                $payload['departed_at'] = $existing->departed_at ?? Carbon::now('UTC');
            }
            $this->saveFlight($aa['callsign'], $payload);

            $stats[$aa['at_airport']]['ground']++;

            // Arrivals win the local/circuit edge case (dep === arr === this airport).
            // Everything else - departing, or no flight plan at all - counts as "departures".
            if ($aa['arr'] === $aa['at_airport']) {
                $stats[$aa['at_airport']]['ground_arrivals']++;
            } else {
                $stats[$aa['at_airport']]['ground_departures']++;
            }
        }

        // Update the Entries in the Database
        foreach ($arrivalAircraft as $airportIcao => $aircraftList) {
            foreach ($aircraftList as $ac) {

                $this->removeStaleCallsign($ac['cid'], $ac['callsign']);
                $seenCallsigns[] = $ac['callsign'];

                $existing = $this->tracked->get($ac['callsign']);
                $changedPlan = $existing && $this->changedPlan($existing, $ac['dep'], $ac['arr']);
                $payload = [
                    'id' => $ac['cid'],
                    'cid' => $ac['cid'],
                    'dep' => $ac['dep'],
                    'ac' => $ac['ac'],
                    'type' => $ac['type'],
                    'arr' => $ac['arr'],
                    'hdg' => $ac['hdg'],
                    'lat' => $ac['lat'],
                    'lon' => $ac['lon'],
                    'speed' => $ac['speed'],
                    'alt' => $ac['alt'],
                    'distance' => $ac['distance'],
                    'route_distance' => $this->routeDistance($existing, $changedPlan, $ac, $airports[$airportIcao], $state),
                    'status' => $ac['status'],
                    'filed_etd' => $ac['filed_etd'],
                    'online' => 1,
                ];
                if ($changedPlan) {
                    $payload += $this->resetLifecyclePayload();
                } elseif ($ac['elt'] !== null) {
                    $payload['elt'] = $ac['elt'];
                    $payload['eibt'] = $ac['eibt'];
                } elseif ($ac['landed'] && ($existing?->landed_at !== null || $existing?->elt !== null)) {
                    // Only a flight that was seen airborne (it had an ELT) has landed - a pilot who connects at
                    // the gate of their destination hasn't flown anything, so it isn't logged as a completed flight
                    $payload['elt'] = null;
                    $payload['eibt'] = null;
                    $payload['landed_at'] = $existing?->landed_at ?? Carbon::now('UTC');
                }

                // First time this callsign has ever been seen inbound to this airport -
                // guarantees every flight shows up in the assignment log, even ones that
                // never end up getting a bay (go offline, turn away, etc).
                if ($existing === null) {
                    AssignmentLog::record($ac['arr'], $ac['callsign'], 'registered', 'Registered - inbound '.$ac['arr'], [
                        'dep' => $ac['dep'], 'ac' => $ac['ac'], 'type' => $ac['type'], 'distance' => $ac['distance'],
                    ], $ac['cid']);
                }

                $this->saveFlight($ac['callsign'], $payload);

                $stats[$ac['arr']]['inbound']++;

                // $existing reflects whatever BayAllocation (a separate job) had already
                // assigned as of its last run - a minute's staleness is fine here, same as
                // the ETA/EIBT figures already shown elsewhere on this flight.
                if ($ac['distance'] <= 200 && $existing?->scheduled_bay !== null) {
                    $stats[$ac['arr']]['inbound_bay_assigned']++;
                }
            }
        }

        // Anything not in this feed is now offline (deleted below once it's been gone for 6 minutes)
        Flights::where('online', 1)->whereNotIn('callsign', array_unique($seenCallsigns))->update(['online' => null]);

        // Alrighty. Need to record that the aircraft arrived at the Airport of choice
        // The parked bay is filled in later by BayAllocation once the aircraft stops at a bay
        $arrivals = Flights::whereNotNull('landed_at')->where('flight_recorded', 0)->where('online', 1)->with('mapBay')->get();
        foreach ($arrivals as $arr) {
            // dd($arr);
            try {
                FlightLogs::create([
                    'callsign' => $arr->callsign,
                    'airline' => FlightLogs::airlineFromCallsign($arr->callsign),
                    'departure' => $arr->dep,
                    'arrival' => $arr->arr,
                    'type' => $arr->type,
                    'aircraft' => $arr->ac,
                    'assigned_bay' => $arr->mapBay?->bay,
                    'user_id' => $arr->cid,
                ]);

                $arr->flight_recorded = 1;
                $arr->save();
            } catch (Exception $e) {
                // One bad row (e.g. a missing arr/type/ac on a NOT NULL column) shouldn't
                // stop the rest of the arrivals from being logged, or skip the offline
                // cleanup and stats update below. flight_recorded stays 0, so it's
                // retried on the next scheduled tick.
                Log::error("FlightData: failed to record flight log for {$arr->callsign}: {$e->getMessage()}");
                app(ErrorReporter::class)->send('[OzBays] Flight Log Failed', "{$arr->callsign} could not be added to the flight logs: {$e->getMessage()}");
            }
        }

        // Delete entries once offline for 15 minutes
        $offlineFlights = Flights::whereNull('online')->where('updated_at', '<', now()->subMinutes(6))->get();

        // dd($offlineFlights);

        foreach ($offlineFlights as $flight) {

            // $flight->arr is whatever the flight is currently filed to, which for a
            // departure sitting at an OzBays airport is its real-world destination (e.g.
            // an overseas ICAO) - not necessarily (or even usually) an OzBays-tracked
            // airport. Only log here if it actually is one, so the assignment log never
            // picks up airports the system doesn't monitor.
            if ($flight->arr !== null && $airports->has($flight->arr)) {
                AssignmentLog::record($flight->arr, $flight->callsign, 'removed', 'Went offline - removed from tracking', [
                    'had_scheduled_bay' => $flight->scheduled_bay !== null,
                    'landed_at' => $flight->landed_at?->toIso8601String(),
                ], $flight->cid);
            }

            // Clear Bay Assignments
            BayAllocations::where('callsign', $flight->id)->delete();

            // Clear Bay Conflicts
            BayConflicts::where('callsign', $flight->id)->delete();

            // Clear the pilot's dashboard bay requests for this flight
            BayRequest::where('user_id', (int) $flight->cid)->where('callsign', $flight->callsign)->delete();

            // Delete the flight
            $flight->delete();
        }

        // Statistics Updates
        foreach ($airports as $airport) {
            $airport->stats_ground = $stats[$airport->icao]['ground'];
            $airport->stats_ground_breakdown = [
                'arrivals' => $stats[$airport->icao]['ground_arrivals'],
                'departures' => $stats[$airport->icao]['ground_departures'],
            ];
            $airport->stats_inbound = $stats[$airport->icao]['inbound'];
            $airport->stats_inbound_bay_assigned = $stats[$airport->icao]['inbound_bay_assigned'];
            $airport->stats_controllers = count($stats[$airport->icao]['controllers']);
            $airport->stats_controller_positions = $this->controllerPositionBadges($stats[$airport->icao]['positions']);
            $airport->save();
        }

        // dd($offlineFlights);
        // dd($)
        // dd($OnGround);
        // dd($landingCalcs);
        // dd($stats);

    }

    // Homepage badge breakdown - DEL/GND/TWR each get their own badge, APP and DEP share one
    // "APP/DEP" badge (online if either is staffed) since smaller fields commonly run them
    // on the same frequency/sector.
    private function controllerPositionBadges(array $positions): array
    {
        return [
            'DEL' => $positions['DEL'] ?? false,
            'GND' => $positions['GND'] ?? false,
            'TWR' => $positions['TWR'] ?? false,
            'APP_DEP' => ($positions['APP'] ?? false) || ($positions['DEP'] ?? false),
        ];
    }

    private function normaliseIcao(?string $icao): ?string
    {
        $icao = strtoupper(trim((string) $icao));

        return $icao === '' ? null : $icao;
    }

    // Departure -> arrival distance the dashboard progress bar measures against. Worked out from the departure
    // airport when the flight is first detected (or its plan changes), then only ever grows if the aircraft is
    // further out than that (e.g. a departure turning away from the arrival). If the departure airport can't be
    // found, the furthest distance seen is used instead.
    private function routeDistance(?Flights $existing, bool $changedPlan, array $ac, Airports $arrival, AirportFlightState $state): int
    {
        $known = $changedPlan ? null : $existing?->route_distance;

        if ($known === null) {
            $departure = app(AirportLocations::class)->coordinates($ac['dep']);
            $known = $departure === null ? 0 : $state->distanceNm($departure['lat'], $departure['lon'], $arrival->lat, $arrival->lon);
        }

        return (int) round(max((float) $known, (float) $ac['distance']));
    }

    // A pilot can only be connected once, so a row for the same CID under another callsign is from before they
    // reconnected. Drop it (and release its bay) straight away rather than leaving it to hold the bay - and show
    // on their dashboard - for the 6 minutes until the offline cleanup.
    private function removeStaleCallsign($cid, string $callsign): void
    {
        $stale = $this->tracked->filter(fn (Flights $flight) => $flight->cid == $cid && $flight->callsign !== $callsign);

        foreach ($stale as $flight) {
            BayAllocations::where('callsign', $flight->id)->delete();
            BayConflicts::where('callsign', $flight->id)->delete();
            $flight->delete();
            $this->tracked->forget($flight->callsign);
        }
    }

    // Only writes when something about the flight has changed
    private function saveFlight(string $callsign, array $payload): void
    {
        $flight = $this->tracked->get($callsign);

        if ($flight === null) {
            $this->tracked->put($callsign, Flights::create(['callsign' => $callsign] + $payload));

            return;
        }

        $flight->update($payload);
    }

    // Taxiing away from the airport it's departing (or, with no flight plan, from a stand it was sitting on).
    // The arrival loop stores "Departing another Airport" for flights between two OzBays airports, so the status
    // alone missed them.
    private function isDepartingFrom(Flights $existing, array $onGround): bool
    {
        if ($onGround['dep'] !== null) {
            return $onGround['dep'] === $onGround['at_airport'] && $onGround['arr'] !== $onGround['at_airport'];
        }

        return in_array($existing->status, ['Arrived', 'On Ground'], true);
    }

    private function changedPlan(Flights $flight, ?string $departure, ?string $arrival): bool
    {
        return $flight->dep !== $departure || $flight->arr !== $arrival;
    }

    private function resetLifecyclePayload(): array
    {
        return [
            'elt' => null,
            'eibt' => null,
            'landed_at' => null,
            'departed_at' => null,
            'arrived_at' => null,
            'flight_recorded' => 0,
        ];
    }
}
