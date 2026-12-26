<?php

namespace App\Jobs;

use App\Jobs\Concerns\MatchesGates;
use App\Models\AeroDataBoxTrialFlight;
use App\Models\Airports;
use App\Services\AeroDataBoxClient;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Compares AeroDataBox's gates with the AirLabs ones LiveBaysJob fetched 2 minutes earlier (still in AirLabsClient's
 * cache, so this never calls AirLabs). Only writes to its own table: live bays and assignments don't use it.
 */
class AeroDataBoxTrialJob implements ShouldQueue
{
    use MatchesGates, Queueable;

    /** @param  array<int, string>  $icaos */
    public function __construct(public array $icaos)
    {
        //
    }

    public function handle(AeroDataBoxClient $aeroDataBox): void
    {
        $tracked = Airports::whereIn('icao', $this->icaos)->pluck('icao')->all();

        foreach ($tracked as $i => $icao) {
            // The plan allows one request a second
            if ($i > 0) {
                Sleep::for(1500)->milliseconds();
            }

            $arrivals = $aeroDataBox->getAirportArrivals($icao);

            if ($arrivals !== null) {
                $this->save($icao, $arrivals);
            }
        }
    }

    private function save(string $icao, array $arrivals): void
    {
        $airLabs = $this->airLabsFlights($icao);
        $rows = [];

        foreach ($arrivals as $flight) {
            $number = strtoupper(str_replace(' ', '', $flight['number'] ?? ''));
            $scheduled = $flight['arrival']['scheduledTime']['utc'] ?? null;

            if ($number === '' || $scheduled === null) {
                continue;
            }

            $scheduled = Carbon::parse($scheduled)->utc();
            $ours = $this->gate($icao, $flight['arrival']['gate'] ?? null, $flight['arrival']['terminal'] ?? null);
            $other = $airLabs === null ? null : $this->closest($airLabs[$number] ?? [], $scheduled);
            $theirs = $this->gate($icao, $other['arr_gate'] ?? null, $other['arr_terminal'] ?? null);

            // Most flights that haven't left yet have no callsign, so it is made from the airline and flight number
            $sentCallsign = $flight['callSign'] ?? null;
            $airline = $flight['airline']['icao'] ?? null;
            $callsign = $sentCallsign ?? ($airline && preg_match('/^[A-Z0-9]{2}(\d+)$/', $number, $m) ? $airline.$m[1] : null);

            // Keyed, as one upsert can't have the same flight twice
            $rows[$number.$scheduled->getTimestamp()] = [
                'airport' => $icao,
                'flight_number' => $number,
                'scheduled_at' => $scheduled->toDateTimeString(),
                'departure' => $flight['departure']['airport']['icao'] ?? null,
                'callsign' => $callsign === null ? null : strtoupper($callsign),
                'callsign_guessed' => $sentCallsign === null,
                'terminal' => $ours['terminal'],
                'gate' => $ours['gate'],
                'bay' => $ours['bay'],
                'airlabs_callsign' => empty($other['flight_icao']) ? null : strtoupper($other['flight_icao']),
                'airlabs_terminal' => $theirs['terminal'],
                'airlabs_gate' => $theirs['gate'],
                'airlabs_bay' => $theirs['bay'],
                'result' => $airLabs === null ? null : $this->compare($ours, $theirs),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            AeroDataBoxTrialFlight::upsert($chunk, ['airport', 'flight_number', 'scheduled_at']);
        }
    }

    /** AirLabs' operating flights by flight number, or null if LiveBaysJob hasn't just fetched them. */
    private function airLabsFlights(string $icao): ?array
    {
        $schedules = Cache::get("airlabs:schedules:{$icao}");

        return $schedules === null ? null : collect($schedules)
            ->filter(fn ($row) => empty($row['cs_flight_iata']) && ! empty($row['flight_iata']))
            ->groupBy(fn ($row) => strtoupper($row['flight_iata']))
            ->toArray();
    }

    // The same number can be there twice, for today and a late one from yesterday. More than 6 hours apart is another day's.
    private function closest(array $flights, Carbon $scheduled): ?array
    {
        $away = fn (array $flight) => empty($flight['arr_time_utc']) ? 0
            : abs(Carbon::parse($flight['arr_time_utc'], 'UTC')->getTimestamp() - $scheduled->getTimestamp());

        return collect($flights)->filter(fn ($flight) => $away($flight) <= 6 * 3600)->sortBy($away)->first();
    }

    /** @return array{terminal: ?string, gate: ?string, bay: ?string} */
    private function gate(string $icao, ?string $gate, ?string $terminal): array
    {
        $gate = trim((string) $gate);
        $flight = ['arrival' => $icao, 'gate' => $gate, 'terminal' => $terminal];

        return ['terminal' => $terminal, 'gate' => $gate === '' ? null : $gate, 'bay' => $gate === '' ? null : $this->findBay($flight)?->bay];
    }

    private function compare(array $ours, array $theirs): string
    {
        if ($ours['gate'] === null || $theirs['gate'] === null) {
            return match (true) {
                $ours['gate'] !== null => AeroDataBoxTrialFlight::ONLY_AERODATABOX,
                $theirs['gate'] !== null => AeroDataBoxTrialFlight::ONLY_AIRLABS,
                default => AeroDataBoxTrialFlight::NEITHER,
            };
        }

        // By bay when both found one. Otherwise by gate, leaving off the letters in front as findBay() does ("A57" is "57").
        $plain = fn (string $gate) => preg_replace('/^[A-Z]+(?=\d)/', '', strtoupper($gate));
        $same = $ours['bay'] !== null && $theirs['bay'] !== null
            ? $ours['bay'] === $theirs['bay']
            : $plain($ours['gate']) === $plain($theirs['gate']);

        return $same ? AeroDataBoxTrialFlight::SAME : AeroDataBoxTrialFlight::DIFFERENT;
    }
}
