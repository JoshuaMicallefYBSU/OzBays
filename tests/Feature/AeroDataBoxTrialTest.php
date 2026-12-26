<?php

namespace Tests\Feature;

use App\Jobs\AeroDataBoxTrialJob;
use App\Models\AeroDataBoxTrialFlight;
use App\Models\Airports;
use App\Models\Bays;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * AeroDataBox's gates compared with AirLabs', without touching live bays.
 */
class AeroDataBoxTrialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        config(['services.aerodatabox.key' => 'test-key-123']);
        $this->airport('YMML');
        foreach (['D50', 'C4'] as $name) {
            Bays::create(['airport' => 'YMML', 'bay' => $name, 'lat' => '0', 'lon' => '0', 'aircraft' => 'B738', 'priority' => 1, 'check_exist' => 1]);
        }
    }

    private function airport(string $icao, string $division = 'PAC'): void
    {
        Airports::create(['icao' => $icao, 'lat' => '0', 'lon' => '0', 'name' => $icao, 'color' => '#fff', 'check_exist' => 1])
            ->forceFill(['division' => $division])->save();
    }

    private function arrival(string $number, ?string $gate, array $extra = []): array
    {
        return $extra + [
            'departure' => ['airport' => ['icao' => 'YMHB']],
            'arrival' => ['scheduledTime' => ['utc' => '2026-12-25 23:05Z']] + ($gate === null ? [] : ['gate' => $gate]),
            'number' => $number,
            'airline' => ['icao' => 'JST'],
        ];
    }

    private function airLabs(string $number, ?string $gate, array $extra = []): array
    {
        return $extra + ['flight_iata' => $number, 'flight_icao' => 'JST'.substr($number, 2), 'arr_gate' => $gate, 'arr_time_utc' => '2026-12-25 23:05'];
    }

    private function runTrial(array $arrivals, ?array $airLabs = [], array $headers = [], array $icaos = ['YMML']): void
    {
        Http::fake(['aerodatabox.p.rapidapi.com/*' => Http::response(['arrivals' => $arrivals], 200, $headers)]);
        if ($airLabs !== null) {
            Cache::put('airlabs:schedules:YMML', $airLabs, 600);
        }

        dispatch_sync(new AeroDataBoxTrialJob($icaos));
    }

    private function results(): array
    {
        return AeroDataBoxTrialFlight::orderBy('id')->pluck('result', 'flight_number')->all();
    }

    public function test_each_flight_is_compared_with_airlabs(): void
    {
        $this->runTrial(
            [$this->arrival('JQ 1', '50'), $this->arrival('JQ 2', '50'), $this->arrival('JQ 3', '50'), $this->arrival('JQ 4', null), $this->arrival('JQ 5', null), $this->arrival('JQ 6', '99')],
            [$this->airLabs('JQ1', 'D50'), $this->airLabs('JQ2', '4'), $this->airLabs('JQ4', '4'), $this->airLabs('JQ6', 'A99')],
        );

        $this->assertSame([
            'JQ1' => 'same', 'JQ2' => 'different', 'JQ3' => 'only_aerodatabox', 'JQ4' => 'only_airlabs', 'JQ5' => 'neither', 'JQ6' => 'same',
        ], $this->results());

        $flight = AeroDataBoxTrialFlight::where('flight_number', 'JQ1')->first();
        $this->assertSame(['D50', 'D50', 'YMHB', 'JST1', true], [$flight->bay, $flight->airlabs_bay, $flight->departure, $flight->callsign, $flight->callsign_guessed]);
        $this->assertSame('2026-12-25 23:05:00', $flight->scheduled_at->toDateTimeString());

        // Only its own table
        $this->assertDatabaseCount('flight_live_bay', 0);
        $this->assertDatabaseCount('flight_live_missing_bays', 0);
    }

    public function test_it_asks_for_the_next_12_hours_of_arrivals(): void
    {
        $this->runTrial([]);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/flights/airports/icao/YMML?')
            && $request['offsetMinutes'] == 0 && $request['durationMinutes'] == 720 && $request['direction'] === 'Arrival'
            && $request->hasHeader('X-RapidAPI-Key', 'test-key-123'));
    }

    public function test_a_later_check_updates_the_same_flight(): void
    {
        $this->runTrial([$this->arrival('JQ 1', null)]);
        Http::clearResolvedInstances();
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        $this->runTrial([$this->arrival('JQ 1', '50', ['callSign' => 'JST1A']), $this->arrival('JQ 1', '50', ['callSign' => 'JST1A'])]);

        $flight = AeroDataBoxTrialFlight::sole();
        $this->assertSame(['50', 'JST1A', false], [$flight->gate, $flight->callsign, $flight->callsign_guessed]);
    }

    public function test_codeshares_and_another_days_flight_are_not_compared(): void
    {
        $this->runTrial([$this->arrival('JQ 1', '50'), $this->arrival('JQ 2', '50')], [
            $this->airLabs('JQ1', '4', ['cs_flight_iata' => 'QF9']),
            $this->airLabs('JQ2', '4', ['arr_time_utc' => '2026-12-24 23:05']),
        ]);

        $this->assertSame(['JQ1' => 'only_aerodatabox', 'JQ2' => 'only_aerodatabox'], $this->results());
    }

    public function test_without_airlabs_data_there_is_no_result(): void
    {
        $this->runTrial([$this->arrival('JQ 1', '50')], null);

        $this->assertSame(['JQ1' => null], $this->results());
    }

    public function test_it_stops_when_the_units_run_out_and_starts_again_when_they_reset(): void
    {
        $this->airport('YBBN');
        $headers = ['X-RateLimit-API-Units-Remaining' => '1', 'X-RateLimit-API-Units-Limit' => '400', 'X-RateLimit-API-Units-Reset' => '3600'];

        $this->runTrial([], [], $headers, ['YMML', 'YBBN']);
        Http::assertSentCount(1);

        $this->travel(2)->hours();
        dispatch_sync(new AeroDataBoxTrialJob(['YMML']));
        Http::assertSentCount(2);
    }

    public function test_a_failure_is_reported_without_the_key(): void
    {
        Http::fake(['*' => Http::response('Invalid key test-key-123', 403)]);
        config(['app.env' => 'production']);

        dispatch_sync(new AeroDataBoxTrialJob(['YMML']));

        $this->assertDatabaseCount('aerodatabox_trial_flights', 0);
        $posted = print_r($this->app->make(\App\Services\DiscordClient::class), true);
        $this->assertStringContainsString('AeroDataBox Failed', $posted);
        $this->assertStringNotContainsString('test-key-123', $posted);
    }

    public function test_the_page_only_shows_airports_in_their_divisions(): void
    {
        $this->airport('KLAX', 'USA');
        $this->runTrial([$this->arrival('JQ 1', '50')], [$this->airLabs('JQ1', 'D50')]);
        AeroDataBoxTrialFlight::create(['airport' => 'KLAX', 'flight_number' => 'UA77', 'scheduled_at' => now()]);

        $url = route('dashboard.admin.aerodatabox-trial');
        $this->get($url)->assertRedirect();
        $this->actingAs($this->member(1))->get($url)->assertForbidden();
        $this->actingAs($this->member(2, 'OzBays: PAC Contributor'))->get($url)->assertOk()
            ->assertSee('JQ1')->assertSee('Same gate')->assertSee('1 of 1')->assertDontSee('UA77')->assertDontSee('KLAX');
        $this->get($url.'?airport=KLAX')->assertOk()->assertDontSee('UA77');
        $this->get($url.'?result=different')->assertOk()->assertSee('No flights match that.');
        $this->actingAs($this->member(3, 'Lead Developer'))->get($url)->assertSee('UA77')->assertSee('No AirLabs data');
    }

    public function test_it_is_scheduled_only_with_a_key_and_never_on_a_local_computer(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->description, 'AeroDataBoxTrialJob'));
        $this->assertSame(['7 */2 * * *', '7 1 * * *'], $events->pluck('expression')->values()->all());

        $runs = fn () => $events->every(fn ($event) => $event->filtersPass($this->app));
        $this->assertTrue($runs());
        config(['services.aerodatabox.key' => null]);
        $this->assertFalse($runs());
        config(['services.aerodatabox.key' => 'x']);
        $this->app['env'] = 'local';
        $this->assertFalse($runs());
        $this->app['env'] = 'testing';
    }

    public function test_old_flights_are_pruned(): void
    {
        foreach ([31, 29] as $days) {
            AeroDataBoxTrialFlight::create(['airport' => 'YMML', 'flight_number' => "JQ{$days}", 'scheduled_at' => now()->subDays($days)]);
        }

        Artisan::call('model:prune', ['--model' => [AeroDataBoxTrialFlight::class]]);

        $this->assertSame('JQ29', AeroDataBoxTrialFlight::sole()->flight_number);
    }
}
