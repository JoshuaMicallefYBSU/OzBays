<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Airports;
use App\Models\BayRequest;
use App\Models\Bays;
use App\Models\Flights;
use App\Services\AircraftSizes;
use App\Services\BayRequestManager;
use App\Services\NavigraphMatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API for VATSIM Radar (docs: /developers/api).
 *
 * Public (no token): tracked flights, live bay status and each airport's stands - with each stand's Navigraph name
 * so Radar can line OzBays bays up with its Navigraph stands.
 *
 * Token protected: read and set a pilot's bay requests. Radar names bays by their Navigraph name, and the pilot's
 * CID + callsign must match a flight OzBays is tracking. The list is the same one the dashboard edits.
 */
class RadarController extends Controller
{
    // Airports OzBays is running live allocation for
    private const LIVE_STATUSES = ['active', 'testing'];

    // How far a stand position sent by Radar may be from the OzBays bay it means
    private const STAND_METRES = 200;

    public function __construct(private BayRequestManager $requests, private AircraftSizes $sizes)
    {
    }

    // ---------- Public ----------

    // GET /api/v1/radar/airports
    public function airports(): JsonResponse
    {
        $airports = Airports::whereIn('status', self::LIVE_STATUSES)->orderBy('icao')->get()
            ->map(fn (Airports $airport) => [
                'icao' => $airport->icao,
                'name' => $airport->name,
                'status' => $airport->status,
                'lat' => $this->coord($airport->lat),
                'lon' => $this->coord($airport->lon),
            ]);

        return response()->json(['airports' => $airports]);
    }

    // GET /api/v1/radar/airports/{icao} - the airport's stands
    public function airport(string $icao): JsonResponse
    {
        $airport = Airports::where('icao', strtoupper($icao))->first();

        if ($airport === null) {
            return $this->error('not_found', 'OzBays does not cover '.strtoupper($icao).'.', 404);
        }

        $stands = Bays::where('airport', $airport->icao)->get()
            ->sortBy('bay', SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn (Bays $bay) => [
                'bay' => $bay->bay,
                'navigraph' => $bay->navigraph,
                'name' => $bay->display_name,
                'terminal' => $bay->terminal,
                'lat' => $this->coord($bay->lat),
                'lon' => $this->coord($bay->lon),
                'max_size' => $this->sizes->largestType($bay->aircraft),
                'aircraft' => $this->list($bay->aircraft, '/'),
                'operators' => $this->list($bay->operators, ','),
                'pax_type' => $bay->pax_type,
            ])
            ->values();

        return response()->json([
            'icao' => $airport->icao,
            'name' => $airport->name,
            'status' => $airport->status,
            'lat' => $this->coord($airport->lat),
            'lon' => $this->coord($airport->lon),
            'stands' => $stands,
        ]);
    }

    // GET /api/v1/radar/bays and /api/v1/radar/bays/{icao} - live status of every bay, keyed by airport
    public function bays(?string $icao = null): JsonResponse
    {
        $airports = Airports::whereIn('status', self::LIVE_STATUSES)
            ->when($icao, fn ($query) => $query->where('icao', strtoupper($icao)))
            ->pluck('icao');

        if ($icao !== null && $airports->isEmpty()) {
            return $this->error('not_found', 'OzBays is not running live bays for '.strtoupper($icao).'.', 404);
        }

        $bays = Bays::whereIn('airport', $airports)->get();
        $flights = Flights::whereIn('callsign', $bays->pluck('callsign')->filter()->unique())->get()->keyBy('callsign');

        $result = [];
        foreach ($airports as $airportIcao) {
            $result[$airportIcao] = [];
        }

        foreach ($bays->sortBy('bay', SORT_NATURAL | SORT_FLAG_CASE) as $bay) {
            $status = $bay->status === 2 ? 'occupied' : (($bay->status === 1 || $bay->callsign !== null) ? 'reserved' : 'available');
            $flight = $bay->callsign !== null ? $flights->get($bay->callsign) : null;

            $result[$bay->airport][] = [
                'bay' => $bay->bay,
                'navigraph' => $bay->navigraph,
                'lat' => $this->coord($bay->lat),
                'lon' => $this->coord($bay->lon),
                'status' => $status,
                'callsign' => $bay->callsign,
                // A planned arrival (reserved bay) - for the "arrival assigned" dot
                'arrival' => $status === 'reserved' && $flight !== null ? [
                    'callsign' => $flight->callsign,
                    'aircraft' => $flight->ac,
                    'departure' => $flight->dep,
                    'eibt' => $flight->eibt?->toIso8601String(),
                ] : null,
            ];
        }

        return response()->json(['airports' => (object) $result]);
    }

    // GET /api/v1/radar/flights - every tracked flight, keyed by callsign
    public function flights(): JsonResponse
    {
        $flights = Flights::where('online', 1)->with('mapBay')->get()
            ->keyBy('callsign')
            ->map(fn (Flights $flight) => [
                'callsign' => $flight->callsign,
                'cid' => is_numeric($flight->cid) ? (int) $flight->cid : null,
                'departure' => $flight->dep,
                'arrival' => $flight->arr,
                'aircraft' => $flight->ac,
                'type' => $flight->type,
                'status' => $flight->status,
                'distance' => is_numeric($flight->distance) ? (int) $flight->distance : null,
                'eibt' => $flight->eibt?->toIso8601String(),
                'assigned_bay' => $this->bayRef($flight->scheduled_bay !== null ? $flight->mapBay : null),
            ]);

        return response()->json(['flights' => (object) $flights->all()]);
    }

    // ---------- Token protected: pilot bay requests ----------

    // GET /api/v1/radar/pilots/{cid}/bay-requests[?callsign=]
    public function showRequests(Request $request, int $cid): JsonResponse
    {
        $flight = $this->trackedFlight($cid, $request->query('callsign'));

        return $flight instanceof JsonResponse ? $flight : response()->json($this->pilotState($flight));
    }

    // PUT /api/v1/radar/pilots/{cid}/bay-requests  {"callsign": "VOZ123", "bays": [{"navigraph": "1", "lat": -33.93, "lon": 151.18}, "58"]}
    // Stand names can repeat at an airport, so a position picks between them. A plain name works when only one bay has it.
    public function saveRequests(Request $request, int $cid): JsonResponse
    {
        $data = $request->validate([
            'callsign' => 'required|string|max:12',
            'bays' => 'present|array|max:'.BayRequest::MAX_REQUESTS,
            'bays.*' => ['required', function ($attribute, $value, $fail) {
                $name = is_array($value) ? ($value['navigraph'] ?? null) : $value;
                if (! is_string($name) || trim($name) === '' || strlen($name) > 32) {
                    $fail('Each bay needs a Navigraph name.');
                } elseif (is_array($value) && (! is_numeric($value['lat'] ?? null) || ! is_numeric($value['lon'] ?? null))) {
                    $fail('A bay sent as an object needs a lat and lon.');
                }
            }],
        ]);

        $flight = $this->trackedFlight($cid, $data['callsign']);
        if ($flight instanceof JsonResponse) {
            return $flight;
        }

        // Navigraph name -> bays, at the flight's arrival airport
        $byName = Bays::where('airport', $flight->arr)->whereNotNull('navigraph')->get()
            ->groupBy(fn (Bays $bay) => strtoupper(trim($bay->navigraph)));

        $fitting = $this->requests->options()->options($flight); // best match first

        $bayIds = [];
        $unknown = [];
        $ambiguous = [];
        foreach ($data['bays'] as $choice) {
            $name = trim(is_array($choice) ? $choice['navigraph'] : $choice);
            $matches = $byName->get(strtoupper($name), collect());

            if (is_array($choice)) {
                $matches = $matches->filter(fn (Bays $bay) => $this->metresTo($bay, $choice) <= self::STAND_METRES)
                    ->sortBy(fn (Bays $bay) => $this->metresTo($bay, $choice))
                    ->values();
            }

            $first = $matches->first();
            if ($first === null) {
                $unknown[] = $name;
                continue;
            }

            // The bays on the same stand as the closest one
            $stand = $matches->filter(fn (Bays $bay) => $bay->id === $first->id
                || (is_numeric($first->lat) && is_numeric($first->lon)
                    && $this->metresTo($bay, ['lat' => $first->lat, 'lon' => $first->lon]) <= NavigraphMatcher::SAME_NAME_METRES));

            if (! is_array($choice) && $stand->count() < $matches->count()) {
                $ambiguous[] = $name;
                continue;
            }

            // An OzBays position (as sent back by GET) means exactly that bay
            if (is_array($choice) && $this->metresTo($first, $choice) <= 1) {
                $bayIds[] = $first->id;
                continue;
            }

            // Otherwise the best bay on the stand that the aircraft fits - free ones first, then in dashboard order.
            // Sending the stand again takes its next bay.
            $left = $stand->reject(fn (Bays $bay) => in_array($bay->id, $bayIds, true));
            $usable = $fitting->whereIn('id', $left->pluck('id'));
            $best = $usable->first(fn ($bay) => $bay['status'] === 'available') ?? $usable->first();
            $bayIds[] = $best['id'] ?? ($left->first() ?? $first)->id;
        }

        if ($unknown !== []) {
            return $this->error('unknown_bay', 'No stand at '.$flight->arr.' has the Navigraph name '.implode(', ', $unknown).'.', 422, $this->pilotState($flight) + ['unknown_bays' => $unknown]);
        }

        if ($ambiguous !== []) {
            return $this->error('ambiguous_bay', 'More than one stand at '.$flight->arr.' is called '.implode(', ', $ambiguous).' - send its lat and lon too.', 422, $this->pilotState($flight) + ['ambiguous_bays' => $ambiguous]);
        }

        return $this->saveFor($flight, $bayIds);
    }

    // DELETE /api/v1/radar/pilots/{cid}/bay-requests[?callsign=]
    public function clearRequests(Request $request, int $cid): JsonResponse
    {
        $flight = $this->trackedFlight($cid, $request->query('callsign'));

        return $flight instanceof JsonResponse ? $flight : $this->saveFor($flight, []);
    }

    private function saveFor(Flights $flight, array $bayIds): JsonResponse
    {
        $error = $this->requests->save($flight, $bayIds, BayRequest::SOURCE_RADAR);

        if ($error !== null) {
            return $this->error($error['error'], $error['message'], 422, $this->pilotState($flight));
        }

        return response()->json($this->pilotState($flight));
    }

    // The flight OzBays is tracking for this pilot - the callsign, when given, must match it
    private function trackedFlight(int $cid, ?string $callsign): Flights|JsonResponse
    {
        $flight = Flights::where('cid', $cid)->first();

        if ($flight === null || $flight->callsign === null) {
            return $this->error('not_tracked', 'OzBays is not tracking a flight for CID '.$cid.'.', 404);
        }

        if ($callsign !== null && $callsign !== '' && strtoupper(trim($callsign)) !== strtoupper($flight->callsign)) {
            return $this->error('callsign_mismatch', 'CID '.$cid.' is flying as '.$flight->callsign.', not '.strtoupper(trim($callsign)).'.', 409);
        }

        return $flight;
    }

    // Pilot's requests and the stands they could choose - only stands with a Navigraph name can be chosen from Radar
    private function pilotState(Flights $flight): array
    {
        $options = $this->requests->options();
        $airport = $options->airportFor($flight);

        $base = [
            'flight' => [
                'callsign' => $flight->callsign,
                'cid' => (int) $flight->cid,
                'departure' => $flight->dep,
                'arrival' => $flight->arr,
                'aircraft' => $flight->ac,
                'status' => $flight->status,
            ],
            'max' => BayRequest::MAX_REQUESTS,
        ];

        if ($airport === null) {
            return ['available' => false] + $base;
        }

        $all = $options->options($flight)->keyBy('id');
        $requested = array_values(array_filter($options->requestedIds($flight), fn ($id) => $all->has($id)));
        $assigned = $flight->scheduled_bay !== null ? $flight->mapBay : null;
        $navigraph = Bays::whereIn('id', $all->keys())->pluck('navigraph', 'id');

        $option = fn (array $bay) => [
            'bay' => $bay['bay'],
            'navigraph' => $navigraph[$bay['id']] ?? null,
            'name' => $bay['name'],
            'terminal' => $bay['terminal'],
            'max_size' => $bay['max_size'],
            'operators' => $bay['operators'],
            'pax_type' => $bay['pax_type'],
            'lat' => $bay['lat'],
            'lon' => $bay['lon'],
            'recommended' => $bay['recommended'],
            'group' => $bay['group'],
            'status' => $bay['status'],
            'status_label' => $bay['status_label'],
        ];

        $base['flight']['airport_name'] = $airport->name;

        return ['available' => true] + $base + [
            'locked' => ($reason = $options->lockReason($flight)) !== null,
            'lock_reason' => $reason,
            'assigned_bay' => $assigned ? $this->bayRef($assigned) + [
                'requested_position' => ($position = array_search($assigned->id, $requested, true)) === false ? null : $position + 1,
            ] : null,
            // Current choices, first choice first. A choice made on the dashboard can be a stand without a
            // Navigraph name - it is still listed (navigraph: null) but can't be re-sent until it has one.
            'requests' => array_map(fn ($id, $index) => ['position' => $index + 1] + $option($all[$id]), $requested, array_keys($requested)),
            'last_change' => $this->requests->lastChange($flight),
            // Best match first - "recommended" stands are the ones normal allocation would also use
            'options' => $all->values()
                ->filter(fn ($bay) => ($navigraph[$bay['id']] ?? null) !== null)
                ->map($option)
                ->values(),
        ];
    }

    private function bayRef(?Bays $bay): ?array
    {
        return $bay === null ? null : [
            'bay' => $bay->bay,
            'navigraph' => $bay->navigraph,
            'name' => $bay->display_name,
            // Stand names can repeat at an airport - the position tells them apart
            'lat' => $this->coord($bay->lat),
            'lon' => $this->coord($bay->lon),
        ];
    }

    private function metresTo(Bays $bay, array $point): float
    {
        return is_numeric($bay->lat) && is_numeric($bay->lon)
            ? NavigraphMatcher::metres((float) $bay->lat, (float) $bay->lon, (float) $point['lat'], (float) $point['lon'])
            : INF;
    }

    private function coord($value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function list(?string $value, string $separator): array
    {
        return array_values(array_filter(array_map('trim', explode($separator, (string) $value)), 'strlen'));
    }

    private function error(string $code, string $message, int $status, array $extra = []): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message] + $extra, $status);
    }
}
