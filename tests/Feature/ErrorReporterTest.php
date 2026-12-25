<?php

namespace Tests\Feature;

use App\Jobs\FlightData;
use App\Services\AirLabsClient;
use App\Services\DiscordClient;
use App\Services\ErrorReporter;
use App\Services\HoppieClient;
use App\Services\VATSIMClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ErrorReporterTest extends TestCase
{
    use RefreshDatabase;

    private const CHANNEL = 123;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.discord.testing.errors' => self::CHANNEL]);
    }

    private function embeds(): array
    {
        return app(DiscordClient::class)->embeds;
    }

    public function test_an_error_on_a_page_is_posted_to_the_errors_channel(): void
    {
        Route::get('/broken', fn () => throw new RuntimeException('It broke'));

        $this->get('/broken?code=abc')->assertStatus(500);

        $this->assertCount(1, $this->embeds());
        $this->assertSame(self::CHANNEL, $this->embeds()[0]['channelId']);
        $this->assertSame('[OzBays] Server Error', $this->embeds()[0]['title']);
        $this->assertStringContainsString('It broke', $this->embeds()[0]['description']);
        $this->assertStringNotContainsString('abc', $this->embeds()[0]['description']);
    }

    public function test_a_missing_page_is_not_an_error(): void
    {
        $this->get('/no-such-page')->assertNotFound();

        $this->assertSame([], $this->embeds());
    }

    public function test_a_repeating_error_is_posted_once_with_a_count_later(): void
    {
        $reporter = app(ErrorReporter::class);

        foreach ([101, 102, 103] as $id) {
            $reporter->send('Job failed', "Flight {$id} failed");
        }
        $reporter->send('Job failed', 'Something different');
        $this->assertCount(2, $this->embeds());

        $this->travel(16)->minutes();
        $reporter->send('Job failed', 'Flight 104 failed');

        $this->assertCount(3, $this->embeds());
        $this->assertStringContainsString('Happened 2 more time(s)', $this->embeds()[2]['description']);
    }

    public function test_long_errors_fit_in_a_discord_embed(): void
    {
        report(new RuntimeException(str_repeat('é', 10000)));
        app(ErrorReporter::class)->send(str_repeat('t', 400), str_repeat('é', 10000));

        foreach ($this->embeds() as $embed) {
            $this->assertLessThanOrEqual(256, mb_strlen($embed['title']));
            $this->assertLessThanOrEqual(4096, mb_strlen($embed['description']));
        }
        $this->assertCount(2, $this->embeds());
    }

    public function test_secrets_are_not_posted(): void
    {
        config(['services.airlabs.key' => 'airlabs-secret', 'services.discord.feedback_webhook' => 'https://discord.com/api/webhooks/1/secret']);

        report(new RuntimeException('GET https://airlabs.co/api/v9/schedules?api_key=airlabs-secret&icao=YSSY failed'));
        report(new RuntimeException('Could not connect for https://discord.com/api/webhooks/1/secret'));
        report(new RuntimeException('http://www.hoppie.nl/connect.html?logon=hoppie-code&from=OZBAYS'));

        $posted = implode("\n", array_column($this->embeds(), 'description'));
        $this->assertStringNotContainsString('secret', $posted);
        $this->assertStringNotContainsString('hoppie-code', $posted);
        $this->assertStringContainsString('icao=YSSY', $posted);
    }

    public function test_discord_being_down_is_logged_and_tried_again(): void
    {
        $discord = $this->mock(DiscordClient::class);
        $discord->shouldReceive('sendMessageWithEmbed')->twice()->andThrow(new RuntimeException('Discord is down'));
        Log::shouldReceive('channel')->with('discord')->twice()->andReturnSelf();
        Log::shouldReceive('error')->twice()->with(Mockery::on(fn ($message) => str_contains($message, 'Discord is down')));

        $reporter = app(ErrorReporter::class);
        $reporter->send('Job failed', 'It broke');
        $reporter->send('Job failed', 'It broke'); // not hammered while it is down
        $this->travel(2)->minutes();
        $reporter->send('Job failed', 'It broke');
    }

    public function test_a_broken_vatsim_feed_is_reported(): void
    {
        $client = Mockery::mock(VATSIMClient::class);
        $client->shouldReceive('getVATSIMData')->andReturn(null);

        (new FlightData($client))->update();

        $this->assertSame(['[OzBays] VATSIM Feed Failed'], array_column($this->embeds(), 'title'));
    }

    public function test_hoppie_and_airlabs_failures_are_reported(): void
    {
        $failing = fn () => new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], 'error {invalid logon code}')]))]);
        $hoppie = new HoppieClient;
        (new \ReflectionProperty($hoppie, 'client'))->setValue($hoppie, $failing());

        $this->assertFalse($hoppie->logon());
        (new \ReflectionMethod(AirLabsClient::class, 'failed'))->invoke(new AirLabsClient, 'schedules request failed', 'YSSY', ['message' => 'Expired key']);

        $this->assertSame(['[OzBays] Hoppie Failed', '[OzBays] AirLabs Failed'], array_column($this->embeds(), 'title'));
        $this->assertStringContainsString('Expired key', $this->embeds()[1]['description']);
    }
}
