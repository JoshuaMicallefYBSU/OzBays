<?php

namespace Tests\Feature;

use App\Jobs\AerodromeUpdates;
use App\Models\Bays;
use App\Models\User;
use App\Services\AirportImporter;
use App\Services\NavigraphMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NavigraphNamesTest extends TestCase
{
    use RefreshDatabase;

    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir().'/ozbays-navigraph-'.uniqid();
        File::ensureDirectoryExists($this->storagePath.'/app/airports');
        $this->app->useStoragePath($this->storagePath);

        Role::firstOrCreate(['name' => 'Pilot']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    private function airport(array $parking): array
    {
        return [
            'icao' => 'YAAA', 'name' => 'Test', 'lat' => -34.9, 'lon' => 138.5, 'settings' => ['status' => 'testing'],
            'parking' => array_map(fn ($bay) => $bay + ['lat' => -34.9, 'lon' => 138.5, 'AC' => 'B738', 'Priority' => 5], $parking),
        ];
    }

    private function writeFile(array $airport): void
    {
        File::put($this->storagePath.'/app/airports/YAAA.json', json_encode($airport));
    }

    private function developer(): User
    {
        DB::table('users')->insert(['id' => 1, 'fname' => 'T', 'lname' => 'U', 'email' => 'u@example.com', 'created_at' => now(), 'updated_at' => now()]);
        $user = User::find(1);
        $user->assignRole('Developer');

        return $user;
    }

    public function test_navigraph_names_are_imported_and_must_be_unique(): void
    {
        $this->writeFile($this->airport(['D1' => ['Navigraph' => ' 1 '], 'D2' => []]));
        (new AerodromeUpdates)->handle();

        $this->assertSame('1', Bays::where('bay', 'D1')->value('navigraph'));
        $this->assertNull(Bays::where('bay', 'D2')->value('navigraph'));

        $errors = app(AirportImporter::class)->validate($this->airport(['D1' => ['Navigraph' => '1'], 'D2' => ['Navigraph' => '1']]));
        $this->assertSame(['Bays D1 and D2 have the same Navigraph name "1".'], $errors);
    }

    public function test_gate_lists_are_read_in_different_shapes(): void
    {
        $matcher = new NavigraphMatcher;

        $plain = $matcher->parseGates(json_encode(['airport' => ['name' => 'Sydney'], 'gates' => [
            ['name' => '57A', 'gate_identifier' => 'x', 'latitude' => -33.1, 'longitude' => 151.2],
            ['name' => '58'],
        ]]));
        $this->assertSame([['name' => '57A', 'lat' => -33.1, 'lon' => 151.2], ['name' => '58', 'lat' => null, 'lon' => null]], $plain);

        $geojson = $matcher->parseGates(json_encode(['type' => 'FeatureCollection', 'features' => [
            ['type' => 'Feature', 'properties' => ['name' => '1'], 'geometry' => ['type' => 'Point', 'coordinates' => [151.2, -33.1]]],
        ]]));
        $this->assertSame([['name' => '1', 'lat' => -33.1, 'lon' => 151.2]], $geojson);

        $this->assertNull($matcher->parseGates('not json'));
        $this->assertNull($matcher->parseGates('{"runways": []}'));
    }

    public function test_bays_are_matched_by_name_then_similar_name_then_position(): void
    {
        $gates = [
            ['name' => 'D1', 'lat' => null, 'lon' => null],
            ['name' => 'Bay 05A', 'lat' => null, 'lon' => null],
            ['name' => 'X9', 'lat' => -33.0, 'lon' => 151.0],
            ['name' => 'OLD', 'lat' => null, 'lon' => null],
        ];

        $rows = (new NavigraphMatcher)->match([
            'D1' => ['lat' => 0, 'lon' => 0],
            '5A' => ['lat' => 0, 'lon' => 0],
            'R9' => ['lat' => -33.0001, 'lon' => 151.0001], // ~14 m from X9
            'R10' => ['lat' => -33.1, 'lon' => 151.1],      // nothing near
            'C1' => ['lat' => 0, 'lon' => 0, 'current' => 'OLD'],
            'C2' => ['lat' => 0, 'lon' => 0, 'current' => 'GONE'],
        ], $gates, [['name' => 'D1', 'lat' => null, 'lon' => null]]);

        $this->assertSame(['D1', 'exact'], [$rows['D1']['name'], $rows['D1']['method']]);
        $this->assertSame(['Bay 05A', 'normalised'], [$rows['5A']['name'], $rows['5A']['method']]);
        $this->assertSame(['X9', 'nearest'], [$rows['R9']['name'], $rows['R9']['method']]);
        $this->assertLessThanOrEqual(NavigraphMatcher::NEAREST_METRES, $rows['R9']['distance']);
        $this->assertSame([null, 'none'], [$rows['R10']['name'], $rows['R10']['method']]);
        $this->assertSame(['OLD', 'current'], [$rows['C1']['name'], $rows['C1']['method']]);
        $this->assertSame(['GONE', false], [$rows['C2']['name'], $rows['C2']['in_list']]);
        $this->assertTrue($rows['D1']['in_arinc']);
        $this->assertFalse($rows['5A']['in_arinc']);
    }

    public function test_admin_can_match_and_save_names_through_the_import_review(): void
    {
        $user = $this->developer();
        $this->writeFile($this->airport(['D1' => [], 'D2' => []]));
        (new AerodromeUpdates)->handle();

        $this->actingAs($user)->get(route('dashboard.admin.airport.navigraph', 'YAAA'))->assertOk()->assertSee('Navigraph gate list (AMDB)');

        $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.match', 'YAAA'), [
            'gates' => json_encode(['gates' => [['name' => 'D1'], ['name' => 'D2']]]),
        ])->assertOk()->assertSee('name="names[D1]" value="D1"', false)->assertSee('Same name');

        $review = $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.apply', 'YAAA'), ['names' => ['D1' => 'D1', 'D2' => '']]);
        $review->assertRedirect();
        $this->assertNull(Bays::where('bay', 'D1')->value('navigraph')); // not until confirmed

        $this->actingAs($user)->get($review->headers->get('Location'))->assertOk()->assertSee('Navigraph Name');
        $this->actingAs($user)->post($review->headers->get('Location'))->assertRedirect(route('dashboard.admin.airport.view', 'YAAA'));

        $this->assertSame('D1', Bays::where('bay', 'D1')->value('navigraph'));
        $this->assertSame('D1', json_decode(File::get($this->storagePath.'/app/airports/YAAA.json'), true)['parking']['D1']['Navigraph']);
    }

    public function test_duplicate_names_are_refused_and_an_airport_needs_a_site_file(): void
    {
        $user = $this->developer();
        $this->writeFile($this->airport(['D1' => [], 'D2' => []]));

        $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.apply', 'YAAA'), ['names' => ['D1' => 'X', 'D2' => 'x']])
            ->assertRedirect(route('dashboard.admin.airport.navigraph', 'YAAA'))
            ->assertSessionHasErrors('names');

        $this->actingAs($user)->get(route('dashboard.admin.airport.navigraph', 'YBBB'))
            ->assertRedirect(route('dashboard.admin.airport.import'));
    }

    public function test_stands_without_a_bay_are_listed_as_new_bays(): void
    {
        $gates = [
            ['name' => 'D1', 'lat' => null, 'lon' => null],
            ['name' => 'R 10', 'lat' => -33.1, 'lon' => 151.1],
            ['name' => 'D2', 'lat' => -33.2, 'lon' => 151.2],
        ];
        $rows = ['D1' => ['name' => 'D1'], 'X' => ['name' => null]];

        $missing = (new NavigraphMatcher)->unmatchedGates($rows, $gates, ['D1', 'X', 'd2']);

        $this->assertSame(['D2', 'R 10'], array_column($missing, 'name'));
        $this->assertSame(['D2', 'R10'], array_column($missing, 'bay'));
        $this->assertSame([true, false], array_column($missing, 'clash')); // a bay called D2 already exists
    }

    public function test_admin_can_create_bays_for_missing_stands_and_download_the_rebuilt_file(): void
    {
        $user = $this->developer();
        $this->writeFile($this->airport(['D1' => []]));
        (new AerodromeUpdates)->handle();

        $gates = json_encode(['gates' => [
            ['name' => 'D1', 'lat' => -34.9, 'lon' => 138.5],
            ['name' => 'D2', 'lat' => -34.91, 'lon' => 138.51],
            ['name' => 'D3', 'lat' => -34.92, 'lon' => 138.52],
            ['name' => 'NOPOS'],
        ]]);

        // Only offered when asked for
        $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.match', 'YAAA'), ['gates' => $gates])
            ->assertOk()->assertDontSee('New Bays');

        $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.match', 'YAAA'), ['gates' => $gates, 'create_missing' => '1'])
            ->assertOk()
            ->assertSee('New Bays')
            ->assertSee('data-navigraph="D2"', false)
            ->assertSee('data-navigraph="NOPOS"', false)
            ->assertSee('No position in the Navigraph data');

        // D3 was unticked, so only D2 is sent
        $review = $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.apply', 'YAAA'), [
            'names' => ['D1' => 'D1'],
            'new_bays' => json_encode([['navigraph' => 'D2', 'lat' => '-34.91', 'lon' => '138.51', 'bay' => 'd2', 'aircraft' => 'a320/b738', 'terminal' => 'T1']]),
        ])->assertRedirect();

        $this->assertFalse(Bays::where('bay', 'D2')->exists()); // not until confirmed
        $this->actingAs($user)->get($review->headers->get('Location'))->assertOk()->assertSee('D2');
        $this->actingAs($user)->post($review->headers->get('Location'))->assertRedirect(route('dashboard.admin.airport.view', 'YAAA'));

        $bay = Bays::where('bay', 'D2')->first();
        $this->assertSame(['D2', 'A320/B738', 'T1', -34.91], [$bay->navigraph, $bay->aircraft, $bay->terminal, (float) $bay->lat]);
        $this->assertFalse(Bays::where('bay', 'D3')->exists());

        // The airport page offers the rebuilt file, which has the new bay in it
        $this->actingAs($user)->get(route('dashboard.admin.airport.view', 'YAAA'))
            ->assertOk()->assertSee('has been rebuilt')->assertSee(route('dashboard.admin.airport.download', 'YAAA'));

        $download = $this->actingAs($user)->get(route('dashboard.admin.airport.download', 'YAAA'))->assertOk()->assertDownload('YAAA.json');
        $file = json_decode(file_get_contents($download->baseResponse->getFile()->getPathname()), true);
        $this->assertSame(['lat' => -34.91, 'lon' => 138.51, 'Operator' => null, 'Terminal' => 'T1', 'AC' => 'A320/B738', 'Type' => null, 'Priority' => 5, 'Navigraph' => 'D2'], $file['parking']['D2']);
        $this->assertSame('D1', $file['parking']['D1']['Navigraph']);
    }

    public function test_new_bays_must_have_an_unused_code_aircraft_and_position(): void
    {
        $user = $this->developer();
        $this->writeFile($this->airport(['D1' => []]));

        foreach ([
            ['bay' => 'd1', 'aircraft' => 'B738', 'lat' => 1, 'lon' => 1],   // already exists
            ['bay' => '', 'aircraft' => 'B738', 'lat' => 1, 'lon' => 1],     // no code
            ['bay' => 'D9', 'aircraft' => '', 'lat' => 1, 'lon' => 1],       // no aircraft
            ['bay' => 'D9', 'aircraft' => 'B738', 'lat' => '', 'lon' => 1],  // no position
        ] as $new) {
            $this->actingAs($user)->post(route('dashboard.admin.airport.navigraph.apply', 'YAAA'), [
                'names' => [], 'new_bays' => json_encode([$new + ['navigraph' => 'X']]),
            ])->assertRedirect(route('dashboard.admin.airport.navigraph', 'YAAA'))->assertSessionHasErrors('names');
        }

        $this->assertArrayNotHasKey('D9', json_decode(File::get($this->storagePath.'/app/airports/YAAA.json'), true)['parking']);
    }

    public function test_pilots_cannot_use_the_navigraph_tool(): void
    {
        DB::table('users')->insert(['id' => 2, 'fname' => 'T', 'lname' => 'U', 'email' => 'p@example.com', 'created_at' => now(), 'updated_at' => now()]);
        $pilot = User::find(2);
        $pilot->assignRole('Pilot');
        $this->writeFile($this->airport(['D1' => []]));

        $this->actingAs($pilot)->get(route('dashboard.admin.airport.navigraph', 'YAAA'))->assertForbidden();
        $this->actingAs($pilot)->get(route('dashboard.admin.airport.download', 'YAAA'))->assertForbidden();
    }
}
