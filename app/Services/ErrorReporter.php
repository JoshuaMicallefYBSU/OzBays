<?php

namespace App\Services;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one way errors reach the Discord errors channel (config/services.php). Unhandled exceptions come through
 * bootstrap/app.php; problems the code recovers from call send().
 *
 * Never throws. Anything that stops an alert being posted is written to storage/logs/discord.log.
 */
class ErrorReporter
{
    private const COLOUR = 'fc0303';

    // The jobs run every minute, so the same error is only posted once in this long, with a count of the repeats
    private const REPEAT_AFTER_MINUTES = 15;

    // How soon to try again when Discord could not be reached
    private const RETRY_AFTER_SECONDS = 60;

    private const OUTAGE_MINUTES = 3;

    // Discord refuses embeds over 256 (title) or 4096 (description) characters
    private const MAX_TITLE = 250;

    private const MAX_DESCRIPTION = 3800;

    public function exception(Throwable $e): void
    {
        try {
            if (app(LostConnectionDetector::class)->causedByLostConnection($e)) {
                $this->databaseOutage($e);

                return;
            }

            $location = $this->location($e);

            $this->send('[OzBays] Server Error', implode("\n", [
                'Message: '.Str::limit($e->getMessage(), 2500),
                'Type: '.$e::class,
                'Location: '.$location,
                $this->source(),
                $this->authUser(),
            ]), $e::class.$location.$e->getMessage());
        } catch (Throwable $failure) {
            $this->logFailure('[OzBays] Server Error', $failure);
        }
    }

    /**
     * Post a problem to the errors channel.
     *
     * @param  string|null  $key  what makes it the same error as an earlier one - the message, unless given
     */
    public function send(string $title, string $message, ?string $key = null): void
    {
        try {
            // Numbers (ids, positions, times) don't make it a different error
            $cacheKey = 'discord-error:'.md5($title.preg_replace('/\d+/', '#', $key ?? $message));
            $now = now()->getTimestamp();
            $last = $this->remembered($cacheKey) ?? ['until' => 0, 'missed' => 0];

            if ($now < $last['until']) {
                $this->remember($cacheKey, ['until' => $last['until'], 'missed' => $last['missed'] + 1]);

                return;
            }

            if ($last['missed'] > 0) {
                $message = Str::limit($message, self::MAX_DESCRIPTION - 100)."\n\nHappened {$last['missed']} more time(s) since the last alert.";
            }

            $this->remember($cacheKey, $this->post($title, $message)
                ? ['until' => $now + self::REPEAT_AFTER_MINUTES * 60, 'missed' => 0]
                : ['until' => $now + self::RETRY_AFTER_SECONDS, 'missed' => $last['missed'] + 1]);
        } catch (Throwable $failure) {
            $this->logFailure($title, $failure);
        }
    }

    // MySQL briefly unavailable (host restarts) - every per-minute job fails, so only alert once it has been down for a
    // few minutes, and at most every 30 minutes. Short blips just recover on the next run.
    private function databaseOutage(Throwable $e): void
    {
        $cache = Cache::store('file');
        $downSince = $cache->get('db-outage:since', now()->getTimestamp());
        $cache->put('db-outage:since', $downSince, now()->addMinutes(10)); // resets after 10 quiet minutes

        $minutesDown = (int) floor((now()->getTimestamp() - $downSince) / 60);
        if ($minutesDown < self::OUTAGE_MINUTES || $cache->has('db-outage:alerted')) {
            return;
        }

        $posted = $this->post(
            '[OzBays] Database Unavailable',
            "MySQL has been unreachable for {$minutesDown} minutes - jobs and pages that use the database are failing.\n"
                ."Message: {$e->getMessage()}",
        );

        $cache->put('db-outage:alerted', true, $posted ? now()->addMinutes(30) : now()->addSeconds(self::RETRY_AFTER_SECONDS));
    }

    private function post(string $title, string $message): bool
    {
        $channel = config('services.discord.'.config('app.env').'.errors');

        if (empty($channel)) {
            Log::channel('discord')->warning('No errors channel is set for the "'.config('app.env').'" environment, so this was not posted: '.$title);

            return false;
        }

        try {
            app(DiscordClient::class)->sendMessageWithEmbed(
                $channel,
                Str::limit($this->withoutSecrets($title), self::MAX_TITLE),
                Str::limit($this->withoutSecrets($message), self::MAX_DESCRIPTION),
                self::COLOUR,
            );

            return true;
        } catch (Throwable $failure) {
            $this->logFailure($title, $failure);

            return false;
        }
    }

    // Tracked in the file cache as the normal cache lives in MySQL. If it can't be used, alerts are posted unthrottled.
    private function remembered(string $key): ?array
    {
        try {
            return Cache::store('file')->get($key);
        } catch (Throwable) {
            return null;
        }
    }

    private function remember(string $key, array $state): void
    {
        try {
            Cache::store('file')->put($key, $state, now()->addDay());
        } catch (Throwable) {
            // Posting twice beats not posting
        }
    }

    // Failed requests to AirLabs, Hoppie and webhooks have their keys in the URL, which ends up in the message
    private function withoutSecrets(string $text): string
    {
        $secrets = array_filter([
            config('app.key'),
            config('database.connections.'.config('database.default').'.password'),
            config('ozsystems.client_secret'),
            config('services.airlabs.key'),
            config('services.aerodatabox.key'),
            config('services.changelog.token'),
            config('services.discord.bot_token'),
            config('services.discord.feedback_webhook'),
            config('services.hoppie.logon'),
            config('services.radar.token'),
        ], fn ($secret) => is_string($secret) && strlen($secret) >= 6);

        $text = str_replace($secrets, '[hidden]', $text);

        return preg_replace('/\b(api_key|logon|code|token|access_token|client_secret|password)=[^&\s"\'`]+/i', '$1=[hidden]', $text) ?? $text;
    }

    // Where in OzBays it went wrong - an error thrown inside a package says little about which of our code caused it
    private function location(Throwable $e): string
    {
        $frames = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];

        foreach ($frames as $frame) {
            if (isset($frame['file']) && str_starts_with($frame['file'], app_path())) {
                return $this->relative($frame['file']).':'.($frame['line'] ?? '?');
            }
        }

        return $this->relative($e->getFile()).':'.$e->getLine();
    }

    private function relative(string $file): string
    {
        return str_replace('\\', '/', Str::after($file, base_path().DIRECTORY_SEPARATOR));
    }

    // The page or command it happened on. Only the path - a query string can hold sign-in codes.
    private function source(): string
    {
        return app()->runningInConsole()
            ? 'Command: artisan '.($_SERVER['argv'][1] ?? '')
            : 'Page: '.request()->method().' /'.ltrim(request()->path(), '/');
    }

    private function authUser(): string
    {
        // Only someone already looked up - finding them now could fail in the same way as the error being reported
        return 'Auth: '.(Auth::hasUser() ? Auth::user()->fullName('FLC') : 'Guest');
    }

    private function logFailure(string $title, Throwable $failure): void
    {
        try {
            Log::channel('discord')->error("Could not post \"{$title}\" to Discord: ".$this->withoutSecrets($failure->getMessage()));
        } catch (Throwable) {
            // Reporting an error must never cause another
        }
    }
}
