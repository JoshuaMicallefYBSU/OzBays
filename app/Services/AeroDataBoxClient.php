<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AeroDataBox through RapidAPI. On trial against AirLabs - see App\Jobs\AeroDataBoxTrialJob.
 */
class AeroDataBoxClient
{
    // What the arrivals board costs per call
    private const UNITS_PER_CALL = 2;

    private const USAGE_KEY = 'aerodatabox:usage';

    /**
     * An airport's arrivals over the next 12 hours (the most one call can cover), operating flights only.
     * Null if the request failed or the plan has no units left.
     */
    public function getAirportArrivals(string $icao): ?array
    {
        $icao = strtoupper($icao);

        if ($this->outOfUnits()) {
            return null;
        }

        try {
            $response = Http::timeout(40)
                ->withHeaders([
                    'X-RapidAPI-Key' => config('services.aerodatabox.key'),
                    'X-RapidAPI-Host' => 'aerodatabox.p.rapidapi.com',
                ])
                ->get("https://aerodatabox.p.rapidapi.com/flights/airports/icao/{$icao}", [
                    'offsetMinutes' => 0,
                    'durationMinutes' => 720,
                    'direction' => 'Arrival',
                    'withLeg' => 'true', // without it there is no departure airport's detail
                    'withCancelled' => 'false',
                    'withCodeshared' => 'false',
                    'withCargo' => 'true',
                    'withPrivate' => 'false',
                    'withLocation' => 'false',
                ]);
        } catch (ConnectionException $e) {
            $this->failed($icao, $e->getMessage());

            return null;
        }

        $this->rememberUsage($response);

        if ($response->failed()) {
            // Used up between two checks, which the next one will know without asking
            if (! $this->outOfUnits()) {
                $this->failed($icao, 'HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300));
            }

            return null;
        }

        return $response->json('arrivals') ?? [];
    }

    /** @return array{remaining: int, limit: int, resets_at: int}|null what the plan had left after the last call */
    public function usage(): ?array
    {
        return Cache::get(self::USAGE_KEY);
    }

    // Stops before the plan runs out, until RapidAPI resets it
    public function outOfUnits(): bool
    {
        $usage = $this->usage();

        return $usage !== null && $usage['remaining'] < self::UNITS_PER_CALL && now()->getTimestamp() < $usage['resets_at'];
    }

    private function rememberUsage(Response $response): void
    {
        $remaining = $response->header('X-RateLimit-API-Units-Remaining');
        if ($remaining === '') {
            return;
        }

        $resetsIn = (int) $response->header('X-RateLimit-API-Units-Reset');

        Cache::put(self::USAGE_KEY, [
            'remaining' => (int) $remaining,
            'limit' => (int) $response->header('X-RateLimit-API-Units-Limit'),
            'resets_at' => now()->getTimestamp() + $resetsIn,
        ], now()->addSeconds(max($resetsIn, 60)));
    }

    private function failed(string $icao, string $error): void
    {
        Log::error('AeroDataBox arrivals request failed', ['icao' => $icao, 'error' => $error]);

        // One alert however many airports it affects
        app(ErrorReporter::class)->send('[OzBays] AeroDataBox Failed', "AeroDataBox arrivals request failed for {$icao}: {$error}", 'arrivals request failed');
    }
}
