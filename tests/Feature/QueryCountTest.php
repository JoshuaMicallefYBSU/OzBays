<?php

namespace Tests\Feature;

use App\Jobs\BayAllocation;
use App\Jobs\FlightData;
use App\Jobs\LiveBaysJob;
use App\Models\Airports;
use App\Models\Bays;
use App\Models\FlightLiveBays;
use App\Models\Flights;
use App\Services\AirLabsClient;
use App\Services\VATSIMClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithBayAllocationSqlite;
use Tests\TestCase;

/**
 * The jobs run every minute (FlightData four times a minute) and the pages below are polled by every viewer, so the
 * number of reads must not grow with the number of flights.
 */
class QueryCountTest extends TestCase
{
    use InteractsWithBayAllocationSqlite;
    use RefreshDatabase;

    private const SMALL = 5;

    private const LARGE = 30;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerBayAllocationSqliteShims();
        $this->fakeDiscordClient();
        Airports::create(['icao' => 'YSSY', 'lat' => -33.9461, 'lon' => 151.1772, 'name' => 'Sydney', 'color' => '#fff', 'check_exist' => 1, 'status' => 'active', 'live_bays' => 1]);
    }

    public static function workloads(): array
    {
        return [
            'FlightData' => ['flightData'],
            'BayAllocation' => ['bayAllocation'],
            'LiveBaysJob' => ['liveBaysJob'],
            'airport ladder' => ['ladder'],
            'live flights API' => ['liveFlights'],
        ];
    }

    #[DataProvider('workloads')]
    public function test_reads_do_not_grow_with_traffic(string $workload): void
    {
        $this->addTraffic(0, self::SMALL);
        $small = $this->selects($workload, self::SMALL);

        $this->addTraffic(self::SMALL, self::LARGE);
        $large = $this->selects($workload, self::LARGE);

        $this->assertSame($small, $large);
    }

    // Aircraft parked on their own bays, each with a real-world gate covering several stands
    private function addTraffic(int $from, int $to): void
    {
        for ($i = $from; $i < $to; $i++) {
            $lat = -33.94 - $i * 0.001;
            Bays::create([
                'airport' => 'YSSY', 'bay' => 'A'.($i + 1), 'lat' => $lat, 'lon' => 151.17, 'aircraft' => 'B738',
                'priority' => 1, 'terminal' => 'T1', 'gate' => 'G'.$i, 'check_exist' => 1,
            ]);
            Flights::create([
                'callsign' => 'QFA'.(100 + $i), 'cid' => 1000 + $i, 'dep' => 'YMML', 'arr' => 'YSSY', 'ac' => 'B738', 'hdg' => 0,
                'type' => 'DOM', 'lat' => $lat, 'lon' => 151.17, 'speed' => 0, 'alt' => 0, 'distance' => 0, 'status' => 'Arrived', 'online' => 1,
            ]);
            FlightLiveBays::create(['callsign' => 'QFA'.(100 + $i), 'airport' => 'YSSY', 'departure' => 'YMML', 'terminal' => 'T1', 'gate' => 'G'.$i, 'match' => 'gate']);
        }
    }

    private function selects(string $workload, int $flights): int
    {
        $this->{$workload}($flights); // settle into a normal run first

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->{$workload}($flights);
        $selects = collect(DB::getQueryLog())->filter(fn ($query) => str_starts_with($query['query'], 'select'))->count();
        DB::disableQueryLog();

        return $selects;
    }

    private function flightData(int $flights): void
    {
        $pilots = array_map(fn ($i) => (object) [
            'callsign' => 'QFA'.(100 + $i), 'cid' => 1000 + $i, 'latitude' => -33.94 - $i * 0.001, 'longitude' => 151.17,
            'groundspeed' => 0, 'altitude' => 0, 'heading' => 0,
            'flight_plan' => (object) ['departure' => 'YMML', 'arrival' => 'YSSY', 'aircraft_short' => 'B738', 'deptime' => '0100'],
        ], range(0, $flights - 1));

        $client = Mockery::mock(VATSIMClient::class);
        $client->shouldReceive('getVATSIMData')->andReturn((object) ['pilots' => $pilots, 'controllers' => []]);
        $this->mock(AirLabsClient::class)->shouldReceive('getAirport')->andReturn(['name' => 'Melbourne', 'lat' => -37.67, 'lon' => 144.84]);

        (new FlightData($client))->update();
    }

    private function bayAllocation(): void
    {
        ob_start();
        (new BayAllocation)->handle();
        ob_end_clean();
    }

    private function liveBaysJob(int $flights): void
    {
        $rows = array_map(fn ($i) => [
            'flight_icao' => 'QFA'.(100 + $i), 'airline_icao' => 'QFA', 'arr_icao' => 'YSSY', 'dep_icao' => 'YMML',
            'arr_gate' => 'G'.$i, 'arr_terminal' => 'T1',
        ], range(0, $flights - 1));
        $this->mock(AirLabsClient::class)->shouldReceive('getAirportArrivals')->andReturn($rows);

        (new LiveBaysJob)->handle();
    }

    private function ladder(): void
    {
        $this->get('/partial/airport/ladder/YSSY?board=arrivals')->assertOk();
    }

    private function liveFlights(): void
    {
        $this->getJson('/api/v1/flights/live')->assertOk();
    }
}
