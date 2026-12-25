<?php

namespace Tests\Feature;

use App\Jobs\AerodromeUpdates;
use App\Models\Airports;
use App\Models\AssignmentLog;
use App\Models\Bays;
use App\Models\ContributorApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** Staff only reach airports in the divisions OzSystems gives them, however they ask. */
class DivisionAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PAC = 'OzBays: PAC Maintainer';

    private const US = 'OzBays: US Maintainer';

    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir().'/ozbays-divisions-'.uniqid();
        File::ensureDirectoryExists($this->storagePath.'/app/airports');
        $this->app->useStoragePath($this->storagePath);

        foreach (['YAAA' => 'PAC', 'KAAA' => 'USA'] as $icao => $division) {
            $this->writeFile($this->airport($icao, $division));
        }
        (new AerodromeUpdates)->handle();
        foreach (['YAAA', 'KAAA'] as $icao) {
            AssignmentLog::record($icao, 'QFA1', 'assigned', "Assigned at {$icao}");
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    public function test_the_airport_list_and_pages_are_limited_to_your_divisions(): void
    {
        foreach ([[self::PAC, 'YAAA', 'KAAA'], [self::US, 'KAAA', 'YAAA'], ['OzBays: US Contributor', 'KAAA', 'YAAA']] as $i => [$role, $mine, $other]) {
            $this->actingAs($this->member($i + 1, $role));

            $this->get(route('dashboard.admin.airport.all'))->assertOk()->assertSee("({$mine})")->assertDontSee("({$other})");
            $this->get(route('dashboard.admin.airport.view', $mine))->assertOk();
            $this->get(route('dashboard.admin.bay.view', [$mine, '1']))->assertOk();
            $this->get(route('dashboard.admin.airport.view', $other))->assertForbidden();
            $this->get(route('dashboard.admin.airport.view', strtolower($other)))->assertForbidden();
            $this->get(route('dashboard.admin.bay.view', [$other, '1']))->assertForbidden();
        }

        $this->actingAs($this->member(9, 'Developer'))->get(route('dashboard.admin.airport.all'))->assertSee('(YAAA)')->assertSee('(KAAA)');
        $this->actingAs($this->member(10))->get(route('dashboard.admin.airport.view', 'YAAA'))->assertForbidden();
    }

    public function test_status_changes_are_limited_to_your_divisions(): void
    {
        $this->actingAs($this->member(1, self::US));

        foreach (['activate', 'live-activate', 'disable', 'live-disable'] as $action) {
            $this->post(route("dashboard.admin.airport.{$action}"), ['icao' => 'YAAA'])->assertForbidden();
            $this->post(route("dashboard.admin.airport.{$action}"), ['icao' => 'KAAA'])->assertRedirect();
        }
        $this->post(route('dashboard.admin.airport.activate'), ['icao' => 'ZZZZ'])->assertNotFound();
        $this->post(route('dashboard.admin.airport.activate'), ['icao' => 'KAAA']);

        $this->assertSame('testing', Airports::where('icao', 'YAAA')->value('status'));
        $this->assertSame('active', Airports::where('icao', 'KAAA')->value('status'));
    }

    public function test_each_role_only_counts_in_its_own_division(): void
    {
        $this->actingAs($this->member(1, self::PAC, alsoRoles: ['OzBays: US Contributor']));

        $this->get(route('dashboard.admin.airport.view', 'YAAA'))->assertOk()->assertSee('Activate Airport</a>', false)->assertSee('Navigraph Names');
        $this->get(route('dashboard.admin.airport.view', 'KAAA'))->assertOk()->assertDontSee('Activate Airport</a>', false)->assertDontSee('Navigraph Names');
        $this->post(route('dashboard.admin.airport.activate'), ['icao' => 'KAAA'])->assertForbidden();
        $this->upload($this->airport('KAAA', 'USA'))->assertSessionHasErrors('airport_file');
    }

    public function test_imports_are_limited_to_your_divisions(): void
    {
        $this->actingAs($this->member(1, self::US));

        $this->upload($this->airport('YBBB', 'PAC'))->assertSessionHasErrors('airport_file'); // new, elsewhere
        $this->upload($this->airport('YAAA', 'PAC'))->assertSessionHasErrors('airport_file'); // someone else's
        $this->upload($this->airport('YAAA', 'USA'))->assertSessionHasErrors('airport_file'); // taking someone else's
        $this->upload($this->airport('KAAA', 'PAC'))->assertSessionHasErrors('airport_file'); // giving theirs away
        $this->upload($this->airport('KBBB', 'EUR'))->assertSessionHasErrors('airport_file'); // no such division
        $this->upload($this->airport('KBBB', null))->assertSessionHasErrors('airport_file');
        $this->assertSame([], File::glob($this->storagePath.'/app/airport-imports/*.json'));

        $review = $this->upload($this->airport('KBBB', 'USA'))->assertSessionHasNoErrors()->headers->get('Location');
        $this->get($review)->assertOk();
        $this->post($review)->assertRedirect(route('dashboard.admin.airport.view', 'KBBB'));
        $this->assertSame('USA', Airports::where('icao', 'KBBB')->value('division'));
    }

    public function test_access_is_checked_again_when_an_import_is_confirmed(): void
    {
        $review = $this->actingAs($this->member(1, self::US))->upload($this->airport('KBBB', 'USA'))->headers->get('Location');

        $this->actingAs($this->member(1, self::PAC)); // moved division since
        $this->get($review)->assertRedirect(route('dashboard.admin.airport.import'));
        $this->post($review)->assertRedirect(route('dashboard.admin.airport.import'));

        $this->assertFalse(Airports::where('icao', 'KBBB')->exists());
    }

    public function test_airport_files_are_limited_to_your_divisions(): void
    {
        $this->actingAs($this->member(1, self::US));

        $this->get(route('dashboard.admin.airport.download', 'KAAA'))->assertOk();
        $this->get(route('dashboard.admin.airport.navigraph', 'KAAA'))->assertOk();
        $this->get(route('dashboard.admin.airport.download', 'YAAA'))->assertForbidden();
        $this->get(route('dashboard.admin.airport.navigraph', 'YAAA'))->assertForbidden();
        $this->post(route('dashboard.admin.airport.navigraph.match', 'YAAA'), ['gates' => '[]'])->assertForbidden();
        $this->post(route('dashboard.admin.airport.navigraph.apply', 'YAAA'), ['names' => []])->assertForbidden();

        // A file with neither a division nor an airport on the site yet
        $this->writeFile($this->airport('KCCC', null));
        $this->get(route('dashboard.admin.airport.download', 'KCCC'))->assertForbidden();
    }

    public function test_a_file_from_before_divisions_keeps_its_airport_where_it_is(): void
    {
        $this->writeFile($this->airport('KAAA', null));
        (new AerodromeUpdates)->handle();
        $this->assertSame('USA', Airports::where('icao', 'KAAA')->value('division'));

        $json = $this->actingAs($this->member(1, self::US))->get(route('dashboard.admin.airport.download', 'KAAA'))->assertOk()->streamedContent();
        $this->assertSame('USA', json_decode($json, true)['division']);
    }

    public function test_re_importing_everything_only_does_your_divisions(): void
    {
        foreach (['YAAA' => 'PAC', 'KAAA' => 'USA'] as $icao => $division) {
            $this->writeFile(['name' => 'Changed'] + $this->airport($icao, $division));
        }

        $this->actingAs($this->member(1, self::US))->get(route('airportsupdate'))->assertOk();

        $this->assertSame('Changed', Airports::where('icao', 'KAAA')->value('name'));
        $this->assertSame('Test YAAA', Airports::where('icao', 'YAAA')->value('name'));
    }

    public function test_deleting_is_limited_to_your_divisions(): void
    {
        $user = app(\App\Services\OzSystems\Members::class)->signedIn([
            'cid' => 1, 'active' => true, 'name' => ['first' => 'A', 'short' => 'A', 'full' => 'A'], 'roles' => [],
            'attributes' => ['delete airports'], 'divisions' => ['USA' => ['delete airports']],
        ]);

        $this->actingAs($user)->delete(route('dashboard.admin.airport.delete', 'YAAA'), ['confirm_icao' => 'YAAA'])->assertForbidden();
        $this->delete(route('dashboard.admin.airport.delete', 'KAAA'), ['confirm_icao' => 'KAAA'])->assertRedirect();

        $this->assertSame(['YAAA'], Airports::pluck('icao')->all());
        $this->assertSame(1, Bays::count());
    }

    public function test_assignment_logs_are_limited_to_your_divisions(): void
    {
        $this->actingAs($this->member(1, self::US, attributes: ['view assignment logs']));
        $this->get(route('dashboard.logs.index'))->assertOk()->assertSee('KAAA')->assertDontSee('YAAA');
        $this->get(route('dashboard.logs.show', 'KAAA'))->assertOk();
        $this->get(route('dashboard.logs.events', ['KAAA', 'QFA1']))->assertOk();
        $this->get(route('dashboard.logs.show', 'YAAA'))->assertForbidden();
        $this->get(route('dashboard.logs.events', ['YAAA', 'QFA1']))->assertForbidden();

        // Of a deleted airport
        Airports::where('icao', 'KAAA')->delete();
        $this->get(route('dashboard.logs.show', 'KAAA'))->assertForbidden();
        $this->actingAs($this->member(2, 'Developer'))->get(route('dashboard.logs.index'))->assertSee('KAAA')->assertSee('YAAA');
        $this->get(route('dashboard.logs.show', 'KAAA'))->assertOk();
    }

    public function test_applications_go_to_the_division_they_are_for(): void
    {
        $this->actingAs($this->member(1))->post(route('dashboard.contribute.store'), ['description' => 'LAX bays'])->assertSessionHasErrors('division');
        $this->post(route('dashboard.contribute.store'), ['division' => 'USA', 'description' => 'LAX bays'])->assertSessionHasNoErrors();
        $application = ContributorApplication::sole();

        $this->actingAs($this->member(2, self::PAC))->get(route('dashboard.admin.applications.index'))->assertOk()
            ->assertDontSee('LAX bays')->assertDontSee('badge-pill badge-warning', false);
        $this->post(route('dashboard.admin.applications.approve', $application))->assertForbidden();
        $this->post(route('dashboard.admin.applications.reject', $application))->assertForbidden();

        $this->actingAs($this->member(3, self::US))->get(route('dashboard.admin.applications.index'))->assertSee('LAX bays');
        $this->post(route('dashboard.admin.applications.approve', $application))
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'Contributor role for USA'));
        $this->assertSame('approved', $application->fresh()->status);
    }

    public function test_attributes_with_no_division_open_no_airports_but_others_still_work(): void
    {
        $user = app(\App\Services\OzSystems\Members::class)->signedIn([
            'cid' => 1, 'active' => true, 'name' => ['first' => 'A', 'short' => 'A', 'full' => 'A'], 'roles' => [],
            'attributes' => ['view data', 'update status', 'import airports', 'manage news'],
        ]);

        $this->actingAs($user)->get(route('dashboard.admin.airport.all'))->assertForbidden();
        $this->get(route('dashboard.admin.airport.import'))->assertForbidden();
        $this->get(route('dashboard.admin.news.index'))->assertOk();
    }

    public function test_the_team_page_goes_by_attributes_and_shows_ozbays_roles(): void
    {
        $this->member(1, 'Lead Developer');
        $this->member(2, 'OzPAX Tester', attributes: []);
        $this->member(3, self::PAC, alsoRoles: ['OzBays: US Contributor']);
        $this->member(4, 'Any Name At All', attributes: ['listed as data team']);

        $this->get(route('team.index'))->assertOk()
            ->assertSeeInOrder(['User1 ', 'Lead Developer', 'User3 ', 'PAC Maintainer, US Contributor', 'User4 ', 'Any Name At All'])
            ->assertDontSee('User2 ');
    }

    /** @return array<string, mixed> */
    private function airport(string $icao, ?string $division): array
    {
        return array_filter([
            'icao' => $icao, 'name' => "Test {$icao}", 'division' => $division, 'lat' => 1.5, 'lon' => 2.5,
            'settings' => ['status' => 'testing'],
            'parking' => ['1' => ['lat' => 1.5, 'lon' => 2.5, 'AC' => 'B738']],
        ], fn ($value) => $value !== null);
    }

    private function writeFile(array $airport): void
    {
        File::put($this->storagePath."/app/airports/{$airport['icao']}.json", json_encode($airport));
    }

    private function upload(array $airport)
    {
        return $this->post(route('dashboard.admin.airport.import.store'), [
            'airport_file' => UploadedFile::fake()->createWithContent('airport.json', json_encode($airport)),
        ]);
    }
}
