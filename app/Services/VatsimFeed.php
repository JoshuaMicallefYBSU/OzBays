<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * VATSIM's datafeed. OzSystems downloads it every 15 seconds for every site on the server, and this reads its file
 * (VATSIM_FEED_FILE). If that isn't there or has stopped being updated, this site downloads the feed itself.
 *
 * This class is the same in OzBays and OzPAX: change both together.
 */
class VatsimFeed
{
    /** Seconds old OzSystems' file may be: two missed updates. */
    private const MAX_AGE = 45;

    private const STATUS_URL = 'https://status.vatsim.net/status.json';

    private const ADDRESS_KEY = 'vatsim.feed_address';

    /**
     * @return object the whole feed: pilots, controllers, atis, ...
     *
     * @throws RuntimeException if it can't be had
     */
    public function get(): object
    {
        return $this->fromOzSystems() ?? $this->download();
    }

    private function fromOzSystems(): ?object
    {
        $file = (string) config('services.vatsim.feed_file');

        if ($file === '') {
            return null;
        }

        clearstatcache(true, $file);
        $savedAt = (int) @filemtime($file);
        $feed = time() - $savedAt <= self::MAX_AGE ? $this->parse((string) @file_get_contents($file)) : null;

        if ($feed === null && Cache::add('vatsim.feed_file_warned', true, now()->addHour())) {
            Log::warning("OzSystems' VATSIM feed is missing or out of date, so this site is downloading its own: {$file}");
        }

        return $feed;
    }

    private function parse(string $json): ?object
    {
        $feed = json_decode($json);

        return is_object($feed) && is_array($feed->pilots ?? null) ? $feed : null;
    }

    private function download(): object
    {
        try {
            // Asked for compressed, it is a quarter of the size
            return $this->parse(Http::withHeaders(['Accept-Encoding' => 'gzip'])->connectTimeout(4)->timeout(10)
                ->get($this->address())->throw()->body()) ?? throw new RuntimeException('it was not the feed');
        } catch (Throwable $e) {
            Cache::forget(self::ADDRESS_KEY); // in case it has moved

            throw new RuntimeException("Could not download the VATSIM feed: {$e->getMessage()}", previous: $e);
        }
    }

    /** Where VATSIM says the feed is. It hardly ever moves, so it is asked for once a day. */
    private function address(): string
    {
        return Cache::remember(self::ADDRESS_KEY, now()->addDay(), fn () => Http::connectTimeout(4)->timeout(5)
            ->get(self::STATUS_URL)->throw()->json('data.v3.0') ?? throw new RuntimeException('no address given'));
    }
}
