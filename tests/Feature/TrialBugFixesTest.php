<?php

namespace Tests\Feature;

use App\Jobs\BayAllocation;
use App\Jobs\FlightData;
use App\Models\Airports;
use App\Models\BayAllocations;
use App\Models\BayConflicts;
use App\Models\Bays;
use App\Models\FlightLogs;
use App\Models\Flights;
use App\Models\User;
use App\Services\VATSIMClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Concerns\FakeDiscordClient;
use Tests\Concerns\InteractsWithBayAllocationSqlite;
use Tests\TestCase;

/**
 * Fixes from the one month trial review.
 */
class TrialBugFixesTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithBayAllocationSqlite;

    private const YSSY = [-33.9461, 151.1772];
    private const YMML = [-37.6733, 144.8433];

    protected function setUp(): void
    {
        parent::setUp();

        Airports::create(['icao' => 'YSSY', 'lat' => self::YSSY[0], 'lon' => self::YSSY[1], 'name' => 'Sydney', 'color' => '#fff', 'check_exist' => 1, 'status' => 'active']);
        Airports::create(['icao' => 'YMML', 'lat' => self::YMML[0], 'lon' => self::YMML[1], 'name' => 'Melbourne', 'color' => '#fff', 'check_exist' => 1, 'status' => 'active']);
    }

    private function pilot(string $callsign, int $cid, float $lat, float $lon, int $speed, ?string $dep = 'YMML', ?string $arr = 'YSSY'): object
    {
        return (object) [
            'callsign' => $callsign, 'cid' => $cid, 'latitude' => $lat, 'longitude' => $lon,
            'groundspeed' => $speed, 'altitude' => $speed > 80 ? 30000 : 0, 'heading' => 0,
            'flight_plan' => $dep === null && $arr === null ? null : (object) ['departure' => $dep, 'arrival' => $arr, 'aircraft_short' => 'B738', 'deptime' => '0100'],
        ];
    }

    private function runFlightData(?array $pilots): void
    {
        $client = Mockery::mock(VATSIMClient::class);
        $client->shouldReceive('getVATSIMData')->andReturn($pilots === null ? null : (object) ['pilots' => $pilots, 'controllers' => []]);

        (new FlightData($client))->update();
    }

    private function user(int $id, ?string $role = null): User
    {
        return $this->member($id, $role ?? 'VATSIM Member');
    }

    // ---- FlightData ----

    public function test_a_pilot_reconnecting_under_a_new_callsign_releases_the_old_flight_straight_away(): void
    {
        $this->runFlightData([$this->pilot('QFA1', 1234567, -35.0, 149.0, 450)]);
        $old = Flights::where('callsign', 'QFA1')->first();
        BayAllocations::create(['airport' => 'YSSY', 'bay' => Bays::create(['airport' => 'YSSY', 'bay' => 'D1', 'lat' => '0', 'lon' => '0', 'aircraft' => 'B738', 'priority' => 1, 'check_exist' => 1])->id,
            'bay_core' => 'D1', 'callsign' => $old->id, 'status' => 'PLANNED', 'eibt' => now(), 'eobt' => now()->addHour()]);

        // Same CID, new callsign, other flights still processed
        $this->runFlightData([$this->pilot('QFA2', 1234567, -35.0, 149.0, 450), $this->pilot('VOZ1', 7654321, -36.0, 147.0, 450)]);

        $this->assertNull(Flights::where('callsign', 'QFA1')->first());
        $this->assertSame(1234567, (int) Flights::where('callsign', 'QFA2')->value('cid'));
        $this->assertSame(1, (int) Flights::where('callsign', 'VOZ1')->value('online'));
        $this->assertDatabaseCount('bay_allocation', 0);
    }

    public function test_a_failed_vatsim_feed_leaves_flights_alone(): void
    {
        $this->runFlightData([$this->pilot('QFA1', 1, -35.0, 149.0, 450)]);

        $this->runFlightData(null);

        $this->assertSame(1, (int) Flights::where('callsign', 'QFA1')->value('online'));
    }

    public function test_only_flights_missing_from_the_feed_go_offline(): void
    {
        $this->runFlightData([$this->pilot('QFA1', 1, -35.0, 149.0, 450), $this->pilot('VOZ1', 2, -36.0, 147.0, 450)]);

        $this->runFlightData([$this->pilot('QFA1', 1, -35.1, 149.1, 450)]);

        $this->assertSame(1, (int) Flights::where('callsign', 'QFA1')->value('online'));
        $this->assertNull(Flights::where('callsign', 'VOZ1')->value('online'));
    }

    public function test_connecting_at_the_destination_gate_is_not_logged_as_a_completed_flight(): void
    {
        // Spawned on the ground at Sydney with a YMML-YSSY plan - never flew
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 0)]);
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 0)]);

        $this->assertDatabaseCount('flight_logs', 0);
    }

    public function test_a_flight_seen_airborne_then_landing_is_logged(): void
    {
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0] + 0.02, self::YSSY[1], 150)]); // short final
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 20)]);         // vacated

        $this->assertSame(1, FlightLogs::where('callsign', 'QFA1')->count());
    }

    public function test_a_second_flight_filed_without_disconnecting_is_logged_too(): void
    {
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0] + 0.02, self::YSSY[1], 150)]);
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 20)]);

        // Refiled at the gate - nothing more to log until the new flight has landed
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 0, 'YSSY', 'YMML')]);
        $this->assertSame(['YSSY'], FlightLogs::pluck('arrival')->all());

        $this->runFlightData([$this->pilot('QFA1', 1, self::YMML[0] + 0.02, self::YMML[1], 150, 'YSSY', 'YMML')]);
        $this->runFlightData([$this->pilot('QFA1', 1, self::YMML[0], self::YMML[1], 20, 'YSSY', 'YMML')]);
        $this->runFlightData([$this->pilot('QFA1', 1, self::YMML[0], self::YMML[1], 0, 'YSSY', 'YMML')]);

        $this->assertSame(['YSSY', 'YMML'], FlightLogs::orderBy('id')->pluck('arrival')->all());
    }

    public function test_departure_between_two_ozbays_airports_gets_a_departed_time(): void
    {
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 0, 'YSSY', 'YMML')]);  // at the gate
        $this->runFlightData([$this->pilot('QFA1', 1, self::YSSY[0], self::YSSY[1], 15, 'YSSY', 'YMML')]); // taxiing

        $this->assertNotNull(Flights::where('callsign', 'QFA1')->value('departed_at'));
    }

    // ---- BayAllocation ----

    public function test_parking_on_a_bay_does_not_conflict_with_the_same_bay_name_at_another_airport(): void
    {
        $this->registerBayAllocationSqliteShims();
        $this->fakeDiscordClient();
        File::shouldReceive('get')->andReturn(json_encode(['Group0' => ['B738']]));

        Bays::create(['airport' => 'YMML', 'bay' => 'D1', 'lat' => self::YMML[0], 'lon' => self::YMML[1], 'aircraft' => 'B738', 'priority' => 1, 'check_exist' => 1]);
        $sydneyD1 = Bays::create(['airport' => 'YSSY', 'bay' => 'D1', 'lat' => self::YSSY[0], 'lon' => self::YSSY[1], 'aircraft' => 'B738', 'priority' => 1, 'check_exist' => 1]);

        // Arrival planned on Sydney D1
        $inbound = Flights::create(['callsign' => 'QFA1', 'cid' => 1, 'dep' => 'YMML', 'arr' => 'YSSY', 'ac' => 'B738', 'hdg' => '0', 'type' => 'DOM',
            'lat' => '-35', 'lon' => '149', 'speed' => '450', 'alt' => '30000', 'distance' => 150, 'status' => 'On Approach', 'online' => 1]);
        BayAllocations::create(['airport' => 'YSSY', 'bay' => $sydneyD1->id, 'bay_core' => 'D1', 'callsign' => $inbound->id, 'status' => 'PLANNED', 'eibt' => now()->addMinutes(30), 'eobt' => now()->addMinutes(75)]);

        // Someone parks on Melbourne D1
        Flights::create(['callsign' => 'VOZ1', 'cid' => 2, 'dep' => 'YMML', 'arr' => 'YSSY', 'ac' => 'B738', 'hdg' => '0', 'type' => 'DOM',
            'lat' => self::YMML[0], 'lon' => self::YMML[1], 'speed' => '0', 'alt' => '0', 'distance' => 380, 'status' => 'Departing another Airport', 'online' => 1]);

        ob_start();
        (new BayAllocation)->handle();
        ob_end_clean();

        $this->assertDatabaseCount('bay_conflict', 0);
        $this->assertSame('PLANNED', BayAllocations::where('callsign', $inbound->id)->value('status'));
    }

    // ---- Routes, settings, API ----

    public function test_job_trigger_routes_are_not_public(): void
    {
        $this->get('/update/airports')->assertRedirect(route('auth.sso.login'));
        $this->actingAs($this->user(1, 'VATSIM Member'))->get('/update/airports')->assertForbidden();

        // Only registered when running locally
        $this->get('/test/vatsim-api')->assertNotFound();
    }

    public function test_admin_airport_pages_need_an_admin_role(): void
    {
        $admin = $this->user(1, 'OzBays: PAC Maintainer');

        foreach (['/admin/airport', '/admin/airport/YSSY', '/admin/aircraft'] as $url) {
            $this->get($url)->assertRedirect(route('auth.sso.login'));
        }

        $this->actingAs($this->user(2, 'VATSIM Member'))->get('/admin/airport')->assertForbidden();
        $this->actingAs($admin)->get('/admin/airport')->assertOk();
    }

    public function test_guests_cannot_load_the_dashboard_flight_partial(): void
    {
        $this->get('/partial/dashboard/flight-info')->assertRedirect(route('auth.sso.login'));
    }

    public function test_ozstrips_gets_the_full_bay_name(): void
    {
        $bay = Bays::create(['airport' => 'YSSY', 'bay' => 'SA15A', 'lat' => '0', 'lon' => '0', 'aircraft' => 'B738', 'priority' => 1, 'check_exist' => 1]);
        Flights::create(['callsign' => 'QFA1', 'cid' => 1, 'dep' => 'YMML', 'arr' => 'YSSY', 'ac' => 'B738', 'hdg' => '0', 'type' => 'DOM',
            'lat' => '-35', 'lon' => '149', 'speed' => '450', 'alt' => '30000', 'distance' => 100, 'status' => 'On Approach', 'online' => 1, 'scheduled_bay' => $bay->id]);

        $this->getJson('/api/v1/ozstrips')->assertOk()->assertJsonPath('0.scheduled_bay', 'SA15A');
    }
}
