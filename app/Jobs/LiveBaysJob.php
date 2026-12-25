<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use App\Models\Airports;
use App\Models\Bays;
use App\Models\FlightLiveBays;
use App\Models\FlightLiveMissingBays;
use App\Services\AirLabsClient;

class LiveBaysJob implements ShouldQueue
{
    use Queueable;

    /** @var array<string, Collection> */
    private array $bays = [];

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
        @set_time_limit(3000);
        @ini_set('max_execution_time', '3000');

        
        ###### Airport Live Bay Updater
        // This function grabs live flight bay assignments for specific airports, and saves that data for the next 24 hours. 
        // All data older than one week gets auto deleted at the beginning of the function. Then goes through each airport via the AIRLABS API and pulls all scheduled arrivals.
        // If it fails at all, then it skips that airport and tries again on the next update.

        // Load the Array Variable for when working this function
        $flight_data = [];

        // Load the Airlabs Client
        $airlabs = app(AirLabsClient::class);

        // Every live bays airport is checked on every run - routes/console.php sets how often that is.
        $airports = Airports::where('live_bays', 1)->get();



        ###### Find the Live Flight information for each airport that is active, and should update this hour
        foreach($airports as $airport){
            $schedules = $airlabs->getAirportArrivals($airport->icao);

            if ($schedules === null) {
                continue;
            }

            // AirLabs returns codeshares as their own rows, pointing at the operating flight via cs_flight_iata.
            // Index the operating flights so a codeshare row without gate info can inherit it.
            $operating = [];
            foreach($schedules as $schedule){
                if (empty($schedule['cs_flight_iata']) && !empty($schedule['flight_iata'])) {
                    $operating[$schedule['flight_iata']] = $schedule;
                }
            }

            foreach($schedules as $schedule){

                $parent = !empty($schedule['cs_flight_iata']) ? ($operating[$schedule['cs_flight_iata']] ?? null) : null;

                $gate     = $schedule['arr_gate'] ?? $parent['arr_gate'] ?? null;
                $terminal = $schedule['arr_terminal'] ?? $parent['arr_terminal'] ?? null;
                $arrival  = $schedule['arr_icao'] ?? $airport->icao;

                // If there is no gate assignment, or no ICAO callsign, then skip adding the data (as it cant be used)
                if(empty($gate) || empty($schedule['flight_icao']) || empty($schedule['airline_icao'])) {
                    continue;
                }

                $flight_data[$arrival][] = [
                    'callsign'      =>  strtoupper($schedule['flight_icao']),
                    'aircraft'      =>  $schedule['aircraft_icao'] ?? null,
                    'operator'      =>  strtoupper($schedule['airline_icao']),
                    'flight_number' =>  $schedule['flight_number'] ?? null,
                    'arrival'       =>  $arrival,
                    'departure'     =>  !empty($schedule['dep_icao']) ? strtoupper($schedule['dep_icao']) : null,
                    'terminal'      =>  $terminal,
                    'gate'          =>  $gate,
                ];
            }
        }


        ###### BAY ALLOCATION CALCULATION - Lets make an entry, and also map it to an existing bay if it is found.
        foreach($flight_data as $airport_data){

            // Rows already stored for these callsigns, so each flight below doesn't have to look for its own
            $stored = collect($airport_data)->pluck('callsign')->unique()->chunk(500)
                ->flatMap(fn ($callsigns) => FlightLiveBays::whereIn('callsign', $callsigns)->orderByDesc('id')->get())
                ->keyBy('callsign');

            foreach($airport_data as $flight){

                $bay = $this->findBay($flight);

                // Not a single bay - is it a gate that walks out to several stands (e.g. YBSU gate "2")?
                if($bay == null && $this->isGateGroup($flight)){
                    $this->store($stored, $flight['callsign'], [
                        'airport'       => $flight['arrival'],
                        'departure'     => $flight['departure'],
                        'terminal'      => $flight['terminal'],
                        'gate'          => $flight['gate'],
                        'match'         => FlightLiveBays::MATCH_GATE,
                        'scheduled_bay' => null,
                    ]);
                    continue;
                }

                if($bay == null){
                    
                    // Add to missing bay database
                    FlightLiveMissingBays::firstOrCreate(['airport' => $flight['arrival'], 'terminal' => $flight['terminal'], 'bay' => $flight['gate']],
                    [
                        'aircraft' => $flight['aircraft'],
                        'callsign' => $flight['callsign'],
                    ]);
                } else {

                    // Bay has been found! Lets add it to the database
                    $this->store($stored, $flight['callsign'], [
                        'airport'       => $flight['arrival'],
                        'departure'     => $flight['departure'],
                        'terminal'      => $flight['terminal'],
                        'gate'          => $flight['gate'],
                        'match'         => FlightLiveBays::MATCH_BAY,
                        'scheduled_bay' => $bay->id,
                    ]);
                }
            }
        }


        ####### Delete all flight entries over 72 hours old.
        FlightLiveBays::where('updated_at', '<', Carbon::now()->subDays(3))->delete();

    }

    private function store(Collection $stored, string $callsign, array $values): void
    {
        $row = $stored->get($callsign);

        if ($row === null) {
            $stored->put($callsign, FlightLiveBays::create(['callsign' => $callsign] + $values));

            return;
        }

        $row->update($values);
    }

    // An airport's bays - loaded once per run, as every flight is matched against them
    private function airportBays(string $icao): Collection
    {
        return $this->bays[$icao] ??= Bays::where('airport', $icao)->get();
    }

    // Gate listed on one or more stands' "Gate" in the airport file
    private function isGateGroup(array $flight): bool
    {
        return Bays::behindGate($this->airportBays($flight['arrival']), $flight['gate'], $flight['terminal'] ?? null)->isNotEmpty();
    }

    // Match an IRL gate to an OzBays bay. Exact match first, then a bay with the same number and any
    // letter prefix (gate "4" -> "C4", "A57" -> "D57", but never "B24"). If that finds more than one
    // bay the gate is ambiguous, so return null and let it be recorded as a missing bay.
    private function findBay(array $flight): ?Bays
    {
        $gate = strtoupper(trim((string) $flight['gate']));

        $bays = $this->airportBays($flight['arrival'])
            ->when($flight['terminal'], fn ($all, $terminal) => $all->filter(fn ($bay) => stripos((string) $bay->terminal, $terminal) !== false));

        $exact = $bays->first(fn ($bay) => strtoupper($bay->bay) === $gate);
        if ($exact !== null) {
            return $exact;
        }

        // A gate group wins over the loose number match below - otherwise YBSU gate "2" would become bay GA2
        if ($this->isGateGroup($flight)) {
            return null;
        }

        // Split the gate into letter prefix, number and sub-stand letter. The prefix is ignored because
        // AirLabs' letters don't always match ours (JST417 at YSSY comes through as "A57", the stand is D57).
        if (! preg_match('/^[A-Z]*(\d+)([A-Z]?)$/', $gate, $m)) {
            return null;
        }
        [, $number, $suffix] = $m;

        $find = fn (string $pattern) => $bays->filter(fn ($bay) => preg_match($pattern, strtoupper($bay->bay)));

        // Same number and sub-stand letter first, so gate "57" is D57 and not ambiguous with D57A/D57B
        $matches = $find('/^[A-Z]*' . $number . $suffix . '$/');

        // Nothing? Allow a sub-stand letter (gate "4" -> "4A")
        if ($matches->isEmpty()) {
            $matches = $find('/^[A-Z]*' . $number . '[A-Z]?$/');
        }

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
