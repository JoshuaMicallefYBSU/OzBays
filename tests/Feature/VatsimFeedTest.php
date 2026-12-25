<?php

namespace Tests\Feature;

use App\Services\VatsimFeed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class VatsimFeedTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'vatsim-feed');
        config(['services.vatsim.feed_file' => $this->file, 'cache.default' => 'array']);
        Cache::flush();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    private function fakeVatsim(mixed ...$feeds): void
    {
        $sequence = Http::sequence();
        foreach ($feeds as $feed) {
            is_int($feed) ? $sequence->pushStatus($feed) : $sequence->push($feed);
        }

        Http::fake([
            'status.vatsim.net/*' => Http::response(['data' => ['v3' => ['https://data.vatsim.test/feed.json']]]),
            'data.vatsim.test/*' => $sequence,
        ]);
    }

    private function feed(string $callsign): array
    {
        return ['pilots' => [['callsign' => $callsign]], 'controllers' => []];
    }

    private function callsign(): string
    {
        return app(VatsimFeed::class)->get()->pilots[0]->callsign;
    }

    public function test_the_feed_is_read_from_ozsystems_without_asking_vatsim(): void
    {
        Http::fake();
        file_put_contents($this->file, json_encode($this->feed('QFA1')));
        touch($this->file, time() - 20);

        $this->assertSame('QFA1', $this->callsign());
        Http::assertNothingSent();
    }

    public function test_the_site_downloads_its_own_while_ozsystems_has_stopped_and_warns_once(): void
    {
        Log::spy();
        file_put_contents($this->file, json_encode($this->feed('OLD')));
        touch($this->file, time() - 120);
        $this->fakeVatsim($this->feed('QFA1'), $this->feed('QFA2'), $this->feed('QFA3'));

        $this->assertSame('QFA1', $this->callsign());
        file_put_contents($this->file, '{"pilots": [{"calls'); // damaged
        $this->assertSame('QFA2', $this->callsign());
        unlink($this->file);
        $this->assertSame('QFA3', $this->callsign());

        Http::assertSentCount(4); // the address once, and three feeds
        Log::shouldHaveReceived('warning')->once();

        // Back to the file as soon as it is updated again
        file_put_contents($this->file, json_encode($this->feed('QFA4')));
        $this->assertSame('QFA4', $this->callsign());
        Http::assertSentCount(4);
    }

    public function test_without_a_file_set_the_site_downloads_its_own(): void
    {
        config(['services.vatsim.feed_file' => null]);
        $this->fakeVatsim($this->feed('QFA1'));

        $this->assertSame('QFA1', $this->callsign());
    }

    public function test_a_feed_that_can_not_be_had_is_an_error_not_an_empty_network(): void
    {
        config(['services.vatsim.feed_file' => null]);
        $this->fakeVatsim(503, 'not the feed', $this->feed('QFA1'));

        foreach (range(1, 2) as $attempt) {
            try {
                $this->callsign();
                $this->fail('A broken feed was used');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Could not download the VATSIM feed', $e->getMessage());
            }
        }

        $this->assertSame('QFA1', $this->callsign());
    }
}
