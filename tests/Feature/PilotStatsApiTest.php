<?php

namespace Tests\Feature;

use App\Models\FlightLogs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PilotStatsApiTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 1234567;
    private const AUTH = ['Authorization' => 'Bearer bot_key'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 10:00:00');
        config(['services.bot.token' => 'bot_key']);
    }

    private function log(string $at, ?string $assigned, ?string $parked, int $cid = self::ME): void
    {
        $log = new FlightLogs([
            'callsign' => 'QFA1', 'departure' => 'YMML', 'arrival' => 'YSSY', 'type' => 'DOM', 'aircraft' => 'B738',
            'assigned_bay' => $assigned, 'parked_bay' => $parked, 'user_id' => $cid,
        ]);
        $log->created_at = $at;
        $log->save();
    }

    public function test_it_needs_the_bots_token_and_a_cid(): void
    {
        $this->getJson('/api/v1/pilot-stats?cid=1')->assertUnauthorized();
        $this->getJson('/api/v1/pilot-stats?cid=1', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
        $this->getJson('/api/v1/pilot-stats', self::AUTH)->assertUnprocessable();

        config(['services.bot.token' => null]);
        $this->getJson('/api/v1/pilot-stats?cid=1', self::AUTH)->assertNotFound();
    }

    public function test_it_gives_where_the_pilot_parked_this_month_and_year(): void
    {
        $this->log('2025-12-31 23:59:00', '9', '9');            // last year
        $this->log('2026-10-01 09:00:00', '5', '5');
        $this->log('2026-11-01 09:00:00', '7', '5');            // somewhere other than assigned
        $this->log('2026-12-01 00:00:00', '12', '12');
        $this->log('2026-12-02 09:00:00', null, '12');          // none assigned
        $this->log('2026-12-03 09:00:00', '5', null);           // never seen to park
        $this->log('2026-12-04 09:00:00', '1', '1', 7654321);   // someone else

        $this->getJson('/api/v1/pilot-stats?cid='.self::ME, self::AUTH)->assertOk()->assertExactJson([
            'month' => ['parked' => 2, 'assigned' => 1, 'parked_as_assigned' => 1, 'top_bay' => ['airport' => 'YSSY', 'bay' => '12', 'times' => 2]],
            'year' => ['parked' => 4, 'assigned' => 3, 'parked_as_assigned' => 2, 'top_bay' => ['airport' => 'YSSY', 'bay' => '12', 'times' => 2]],
        ]);

        $this->getJson('/api/v1/pilot-stats?cid=1', self::AUTH)->assertOk()
            ->assertJsonPath('year', ['parked' => 0, 'assigned' => 0, 'parked_as_assigned' => 0, 'top_bay' => null]);
    }
}
