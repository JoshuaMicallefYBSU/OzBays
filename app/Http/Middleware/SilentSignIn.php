<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Auth\AuthController;
use App\Services\OzSystems\Members;
use App\Services\OzSystems\OzSystemsClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Once per browser session, asks OzSystems whether a guest is already signed in there. It returns them signed in, or
 * as the guest they were, without ever asking for anything.
 */
class SilentSignIn
{
    /** In the session once it has been asked. */
    public const CHECKED = 'ozsystems_checked';

    /** Set on logging out here, so that the check does not sign them straight back in. */
    public const SIGNED_OUT_COOKIE = 'ozbays_signed_out';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldCheck($request)) {
            return $next($request);
        }

        $request->session()->put(self::CHECKED, true);

        return app(AuthController::class)->redirectToOzSystems($request, $request->fullUrl(), silent: true);
    }

    private function shouldCheck(Request $request): bool
    {
        return OzSystemsClient::connected()
            && $request->isMethod('GET')
            // A person opening a page - not a bot, script, image, frame or prefetch
            && $request->header('Sec-Fetch-Mode') === 'navigate'
            && $request->header('Sec-Fetch-Dest') === 'document'
            && ! $request->header('Sec-Purpose')
            && ! $request->is('auth/*', 'map/embed', 'partial/*', 'airports/*/flights/*/display')
            && ! $request->has('sso') // a browser that keeps no cookies would otherwise go round for ever
            && ! $request->hasCookie(self::SIGNED_OUT_COOKIE)
            && ! $request->session()->has(self::CHECKED)
            && $request->user() === null
            // Nobody is sent to OzSystems while it is down
            && app(Members::class)->minutesOld() < 12;
    }
}
