<?php

namespace Tests\Feature;

use App\Jobs\BayAllocation;
use App\Models\Airports;
use App\Models\AssignmentLog;
use App\Models\BayRequest;
use App\Models\Bays;
use App\Models\Flights;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\Concerns\InteractsWithBayAllocationSqlite;
use Tests\TestCase;

class RadarApiTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithBayAllocationSqlite;

    private const CID = 1234567;
    private const TOKEN = 'radar-test-token';

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerBayAllocationSqliteShims();
        $this->fakeDiscordClient();
        config(['services.radar.token' => self::TOKEN]);

        Airports::create(['icao' => 'YSSY', 'lat' => '-33.9', 'lon' => '151.1', 'name' => 'Sydney', 'color' => '#fff', 'status' => 'active', 'check_exist' => 1]);
    }

    private function flight(array $extra = []): Flights
    {
        return Flights::create($extra + [
            'callsign' => 'JST511', 'cid' => self::CID, 'dep' => 'YMML', 'arr' => 'YSSY', 'ac' => 'A320',
            'hdg' => '0', 'type' => 'DOM', 'lat' => '-34.5', 'lon' => '150.0', 'speed' => '450',
            'alt' => '35000', 'distance' => 300, 'elt' => null, 'eibt' => now()->addMinutes(40), 'status' => 'Inbound', 'online' => 1,
        ]);
    }

    private function bay(string $name, array $extra = []): Bays
    {
        return Bays::create($extra + [
            'airport' => 'YSSY', 'bay' => $name, 'lat' => '-33.95', 'lon' => '151.15', 'aircraft' => 'A320/B738',
            'priority' => 1, 'operators' => null, 'pax_type' => null, 'status' => null, 'callsign' => null, 'check_exist' => 1,
            'navigraph' => 'N'.$name,
        ]);
    }

    private function radar(): static
    {
        return $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    private function url(int $cid = self::CID): string
    {
        return '/api/v1/radar/pilots/'.$cid.'/bay-requests';
    }

    // ---------- Public ----------

    public function test_flights_are_keyed_by_callsign_with_the_assigned_bay(): void
    {
        $bay = $this->bay('D57A');
        $this->flight(['scheduled_bay' => $bay->id]);
        $this->flight(['callsign' => 'QFA1', 'cid' => 999]);

        $this->getJson('/api/v1/radar/flights')
            ->assertOk()
            ->assertJsonPath('flights.JST511.arrival', 'YSSY')
            ->assertJsonPath('flights.JST511.assigned_bay', ['bay' => 'D57A', 'navigraph' => 'ND57A', 'name' => 'D57A', 'lat' => -33.95, 'lon' => 151.15])
            ->assertJsonPath('flights.QFA1.assigned_bay', null);
    }

    public function test_bays_show_live_status_and_the_planned_arrival(): void
    {
        $this->flight();
        $this->bay('1', ['status' => 1, 'callsign' => 'JST511']);
        $this->bay('2', ['status' => 2, 'callsign' => 'QFA1']);
        $this->bay('3');
        Airports::create(['icao' => 'YXXX', 'lat' => '0', 'lon' => '0', 'name' => 'Off', 'color' => '#fff', 'status' => 'disabled', 'check_exist' => 1]);

        $bays = collect($this->getJson('/api/v1/radar/bays')->assertOk()->json('airports.YSSY'))->keyBy('bay');

        $this->assertSame('reserved', $bays['1']['status']);
        $this->assertSame('JST511', $bays['1']['arrival']['callsign']);
        $this->assertSame('N1', $bays['1']['navigraph']);
        $this->assertSame('occupied', $bays['2']['status']);
        $this->assertNull($bays['2']['arrival']);
        $this->assertSame('available', $bays['3']['status']);

        $this->getJson('/api/v1/radar/bays')->assertJsonMissingPath('airports.YXXX');
        $this->getJson('/api/v1/radar/bays/yssy')->assertOk()->assertJsonCount(3, 'airports.YSSY');
        $this->getJson('/api/v1/radar/bays/YXXX')->assertNotFound()->assertJson(['error' => 'not_found']);
    }

    public function test_airport_lists_its_stands_with_coordinates_and_navigraph_names(): void
    {
        $this->bay('D57A', ['aircraft' => 'A320/A333', 'operators' => 'VOZ, JST']);

        $this->getJson('/api/v1/radar/airports/YSSY')
            ->assertOk()
            ->assertJsonPath('stands.0.bay', 'D57A')
            ->assertJsonPath('stands.0.navigraph', 'ND57A')
            ->assertJsonPath('stands.0.lat', -33.95)
            ->assertJsonPath('stands.0.max_size', 'A333')
            ->assertJsonPath('stands.0.operators', ['VOZ', 'JST']);

        $this->getJson('/api/v1/radar/airports')->assertOk()->assertJsonPath('airports.0.icao', 'YSSY');
        $this->getJson('/api/v1/radar/airports/ZZZZ')->assertNotFound();
    }

    // ---------- Token ----------

    public function test_bay_request_endpoints_need_the_token(): void
    {
        $this->flight();

        $this->getJson($this->url())->assertUnauthorized()->assertJson(['error' => 'unauthorized']);
        $this->withHeader('Authorization', 'Bearer wrong')->putJson($this->url(), ['callsign' => 'JST511', 'bays' => []])->assertUnauthorized();

        // No token configured - everything refused
        config(['services.radar.token' => null]);
        $this->radar()->getJson($this->url())->assertUnauthorized();
    }

    // ---------- Pilot bay requests ----------

    public function test_radar_can_set_requests_by_navigraph_name_and_the_dashboard_sees_them(): void
    {
        $this->flight();
        $a = $this->bay('1');
        $b = $this->bay('2');
        $this->bay('3', ['navigraph' => null]); // not mapped - never offered to Radar

        $response = $this->radar()->putJson($this->url(), ['callsign' => 'jst511', 'bays' => ['n2', 'N1']])
            ->assertOk()
            ->assertJsonPath('requests.0.bay', '2')
            ->assertJsonPath('requests.0.position', 1)
            ->assertJsonPath('requests.1.navigraph', 'N1')
            ->assertJsonPath('last_change.source', 'radar')
            ->assertJsonPath('last_change.source_label', 'VATSIM Radar');

        $this->assertSame(['1', '2'], collect($response->json('options'))->pluck('bay')->sort()->values()->all());
        $this->assertSame([$b->id, $a->id], BayRequest::orderBy('position')->pluck('bay_id')->all());
        $this->assertSame(['radar'], BayRequest::distinct()->pluck('source')->all());

        // The pilot's dashboard shows the same list and where it came from
        DB::table('users')->insert(['id' => self::CID, 'fname' => 'T', 'lname' => 'U', 'email' => 'u@example.com', 'created_at' => now(), 'updated_at' => now()]);
        Role::firstOrCreate(['name' => 'Pilot']);
        $user = User::find(self::CID);
        $user->assignRole('Pilot');

        $this->actingAs($user)->getJson(route('dashboard.bayRequests.show'))
            ->assertJson(['requests' => [$b->id, $a->id], 'last_change' => ['source' => 'radar']]);

        // ...and a change there shows on Radar
        $this->actingAs($user)->postJson(route('dashboard.bayRequests.save'), ['bays' => [$a->id]])->assertOk();
        $this->radar()->getJson($this->url().'?callsign=JST511')
            ->assertOk()
            ->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.navigraph', 'N1')
            ->assertJsonPath('last_change.source', 'dashboard')
            ->assertJsonPath('last_change.source_label', 'OzBays');
    }

    public function test_a_dashboard_choice_without_a_navigraph_name_is_still_listed(): void
    {
        $this->flight();
        $unmapped = $this->bay('9', ['navigraph' => null]);
        BayRequest::create(['user_id' => self::CID, 'callsign' => 'JST511', 'airport' => 'YSSY', 'bay_id' => $unmapped->id, 'position' => 1]);

        $this->radar()->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('requests.0.bay', '9')
            ->assertJsonPath('requests.0.navigraph', null)
            ->assertJsonCount(0, 'options');
    }

    public function test_radar_requests_follow_the_same_rules_as_the_dashboard(): void
    {
        $this->flight();
        $this->bay('1');
        $this->bay('2');
        $this->bay('3');
        $this->bay('4');
        $this->bay('5', ['aircraft' => 'E190']);
        $this->bay('6', ['airport' => 'YMML', 'navigraph' => 'MEL6']);

        // Unknown names, including a stand at another airport
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N1', 'MEL6', 'NOPE']])
            ->assertStatus(422)->assertJson(['error' => 'unknown_bay', 'unknown_bays' => ['MEL6', 'NOPE'], 'available' => true]);

        // Too small for the aircraft
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N5']])
            ->assertStatus(422)->assertJson(['error' => 'not_allowed']);

        // More than 3, duplicates, no callsign
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N1', 'N2', 'N3', 'N4']])->assertStatus(422)->assertJsonValidationErrors('bays');
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N1', 'n1']])->assertStatus(422)->assertJson(['error' => 'invalid']);
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => [['navigraph' => 'N1']]])->assertStatus(422)->assertJsonValidationErrors('bays.0');
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => [5]])->assertStatus(422)->assertJsonValidationErrors('bays.0');
        $this->radar()->putJson($this->url(), ['bays' => ['N1']])->assertStatus(422)->assertJsonValidationErrors('callsign');

        $this->assertSame(0, BayRequest::count());
    }

    public function test_stands_sharing_a_navigraph_name_are_picked_by_position(): void
    {
        $this->flight();
        $intl = $this->bay('I1', ['navigraph' => '1', 'lat' => '-33.9287', 'lon' => '151.1683']);
        $dom = $this->bay('D1', ['navigraph' => '1', 'lat' => '-33.9319', 'lon' => '151.1807']);

        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['1']])
            ->assertStatus(422)->assertJson(['error' => 'ambiguous_bay', 'ambiguous_bays' => ['1']]);

        // Radar's position is a little off the OzBays one
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => [
            ['navigraph' => '1', 'lat' => -33.9321, 'lon' => 151.1806],
            ['navigraph' => '1', 'lat' => -33.9288, 'lon' => 151.1682],
        ]])->assertOk();
        $this->assertSame([$dom->id, $intl->id], BayRequest::orderBy('position')->pluck('bay_id')->all());

        // A stand with that name OzBays doesn't have is never swapped for another one
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => [['navigraph' => '1', 'lat' => -33.95, 'lon' => 151.15]]])
            ->assertStatus(422)->assertJson(['error' => 'unknown_bay']);
    }

    public function test_several_bays_on_one_stand(): void
    {
        $this->flight();
        $i6 = $this->bay('I6', ['navigraph' => '6', 'lat' => '-33.932465', 'lon' => '151.167857', 'status' => 2, 'callsign' => 'QFA1']);
        $i6a = $this->bay('I6A', ['navigraph' => '6', 'lat' => '-33.932411', 'lon' => '151.168263', 'aircraft' => 'E190']); // too small
        $i6b = $this->bay('I6B', ['navigraph' => '6', 'lat' => '-33.932993', 'lon' => '151.167926']);
        $ids = fn () => BayRequest::orderBy('position')->pluck('bay_id')->all();

        // One stand, so the plain name is fine - takes the free bay that fits
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['6']])->assertOk();
        $this->assertSame([$i6b->id], $ids());

        // The same with Navigraph's position, nearest to the bay that's too small. Sent again, it takes the next bay.
        $stand = ['navigraph' => '6', 'lat' => -33.93245, 'lon' => 151.16820];
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => [$stand, $stand]])->assertOk();
        $this->assertSame([$i6b->id, $i6->id], $ids());

        // What GET returns can be sent straight back
        $sent = collect($this->radar()->getJson($this->url())->json('requests'))->reverse()
            ->map(fn ($bay) => ['navigraph' => $bay['navigraph'], 'lat' => $bay['lat'], 'lon' => $bay['lon']])->values()->all();
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => $sent])->assertOk();
        $this->assertSame([$i6->id, $i6b->id], $ids());

        // Asking for the small bay itself is still refused
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => [['navigraph' => '6', 'lat' => -33.932411, 'lon' => 151.168263]]])
            ->assertStatus(422)->assertJson(['error' => 'not_allowed']);
    }

    public function test_the_pilot_must_have_a_tracked_flight_with_that_callsign(): void
    {
        $this->radar()->getJson($this->url())->assertNotFound()->assertJson(['error' => 'not_tracked']);

        $this->flight();
        $this->bay('1');

        $this->radar()->putJson($this->url(), ['callsign' => 'VOZ1', 'bays' => ['N1']])->assertStatus(409)->assertJson(['error' => 'callsign_mismatch']);
        $this->radar()->getJson($this->url().'?callsign=VOZ1')->assertStatus(409);
        $this->radar()->getJson($this->url(7654321))->assertNotFound();

        // A flight not into an OzBays airport
        Flights::query()->update(['arr' => 'NZAA']);
        $this->radar()->getJson($this->url())->assertOk()->assertJson(['available' => false]);
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => []])->assertStatus(422)->assertJson(['error' => 'not_ozbays_airport']);
    }

    public function test_requests_lock_once_a_bay_is_assigned_and_can_be_cleared_before(): void
    {
        $flight = $this->flight();
        $a = $this->bay('1');
        $this->bay('2');

        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N1', 'N2']])->assertOk();
        $this->radar()->deleteJson($this->url().'?callsign=JST511')->assertOk()->assertJson(['requests' => [], 'last_change' => null]);
        $this->assertSame(0, BayRequest::count());

        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N1']])->assertOk();
        $flight->update(['scheduled_bay' => $a->id]);

        $this->radar()->getJson($this->url())
            ->assertJson(['locked' => true, 'assigned_bay' => ['bay' => '1', 'navigraph' => 'N1', 'requested_position' => 1]]);
        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N2']])->assertStatus(422)->assertJson(['error' => 'locked']);
        $this->radar()->deleteJson($this->url())->assertStatus(422);
    }

    public function test_the_assignment_log_records_where_the_winning_requests_came_from(): void
    {
        $flight = $this->flight(['status' => 'On Approach', 'distance' => 150, 'speed' => '300']);
        $this->bay('1', ['operators' => 'JST']);
        $requested = $this->bay('2', ['priority' => 9]);

        $this->radar()->putJson($this->url(), ['callsign' => 'JST511', 'bays' => ['N2']])->assertOk();

        (new BayAllocation)->handle();

        $this->assertSame($requested->id, $flight->fresh()->scheduled_bay);
        $this->assertSame('radar', AssignmentLog::where('event_type', 'requested_bay_match')->first()->payload['source']);
    }
}
