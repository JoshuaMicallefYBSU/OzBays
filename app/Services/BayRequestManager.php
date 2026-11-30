<?php

namespace App\Services;

use App\Models\BayRequest;
use App\Models\Flights;
use Illuminate\Support\Facades\DB;

/**
 * Reads and saves a pilot's bay requests (up to 3 bays, first choice first). Shared by the dashboard
 * "Request a Bay" card and the VATSIM Radar API, so both follow exactly the same rules. There is one list per
 * flight - either side can change it, and the list records where it was last changed from.
 */
class BayRequestManager
{
    public function __construct(private BayRequestOptions $options)
    {
    }

    public function options(): BayRequestOptions
    {
        return $this->options;
    }

    /**
     * Replace the flight's requests with these bay ids, in order. Returns null when saved, or
     * ['error' => code, 'message' => text] when the change isn't allowed.
     */
    public function save(Flights $flight, array $bayIds, string $source): ?array
    {
        if ($this->options->airportFor($flight) === null) {
            return ['error' => 'not_ozbays_airport', 'message' => 'No flight into an OzBays airport was found for this pilot.'];
        }

        if (($reason = $this->options->lockReason($flight)) !== null) {
            return ['error' => 'locked', 'message' => $reason];
        }

        $bayIds = array_values(array_map('intval', $bayIds));

        if (count($bayIds) > BayRequest::MAX_REQUESTS || count($bayIds) !== count(array_unique($bayIds))) {
            return ['error' => 'invalid', 'message' => 'Choose up to '.BayRequest::MAX_REQUESTS.' different bays.'];
        }

        // Only bays at the arrival airport the aircraft actually fits on
        if (array_diff($bayIds, $this->options->options($flight)->pluck('id')->all()) !== []) {
            return ['error' => 'not_allowed', 'message' => 'One or more of those bays can\'t be requested for this flight.'];
        }

        DB::transaction(function () use ($flight, $bayIds, $source) {
            // A pilot only flies one flight at a time - anything left from an earlier flight goes too
            BayRequest::where('user_id', (int) $flight->cid)->delete();

            foreach ($bayIds as $index => $bayId) {
                BayRequest::create([
                    'user_id' => (int) $flight->cid,
                    'callsign' => $flight->callsign,
                    'airport' => $flight->arr,
                    'bay_id' => $bayId,
                    'position' => $index + 1,
                    'source' => $source,
                ]);
            }
        });

        return null;
    }

    // Where and when the flight's requests were last set - null when none are set
    public function lastChange(Flights $flight): ?array
    {
        $latest = BayRequest::forFlight($flight)->reorder()->latest('updated_at')->latest('id')->first();

        if ($latest === null) {
            return null;
        }

        return [
            'source' => $latest->source,
            'source_label' => BayRequest::SOURCES[$latest->source] ?? $latest->source,
            'at' => $latest->updated_at?->toIso8601String(),
        ];
    }

    // Everything the dashboard card shows for the flight
    public function dashboardState(?Flights $flight): array
    {
        $airport = $flight ? $this->options->airportFor($flight) : null;

        if ($airport === null) {
            return ['available' => false, 'max' => BayRequest::MAX_REQUESTS];
        }

        $options = $this->options->options($flight);
        $requested = $this->options->requestedIds($flight);
        $assigned = $flight->scheduled_bay !== null ? $flight->mapBay : null;

        return [
            'available' => true,
            'max' => BayRequest::MAX_REQUESTS,
            'flight' => [
                'callsign' => $flight->callsign,
                'aircraft' => $flight->ac,
                'arrival' => $flight->arr,
                'airport_name' => $airport->name,
                'airport_lat' => is_numeric($airport->lat) ? (float) $airport->lat : null,
                'airport_lon' => is_numeric($airport->lon) ? (float) $airport->lon : null,
                'operator' => strtoupper(substr((string) $flight->callsign, 0, 3)),
                'type' => $flight->type,
            ],
            'locked' => ($reason = $this->options->lockReason($flight)) !== null,
            'lock_reason' => $reason,
            'assigned_bay' => $assigned ? [
                'id' => $assigned->id,
                'name' => $assigned->display_name,
                'requested_position' => ($position = array_search($assigned->id, $requested, true)) === false ? null : $position + 1,
            ] : null,
            // Requested bays that are still on offer (a bay removed by an airport update drops out)
            'requests' => array_values(array_intersect($requested, $options->pluck('id')->all())),
            'last_change' => $this->lastChange($flight),
            'options' => $options,
        ];
    }
}
