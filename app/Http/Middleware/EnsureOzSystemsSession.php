<?php

namespace App\Http\Middleware;

use App\Services\OzSystems\Members;
use App\Services\OzSystems\OzSystemsClient;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Signs out anyone suspended or removed in OzSystems, and sessions it has ended (or that began before it was used). */
class EnsureOzSystemsSession
{
    public const SIGNED_IN_AT = 'ozsystems_signed_in_at';

    public function handle(Request $request, Closure $next): Response
    {
        // Someone suspended or removed is no longer found, but their session still says they signed in
        $user = $request->user();

        if (! OzSystemsClient::connected() || ($user === null && ! $request->session()->has(self::SIGNED_IN_AT))) {
            return $next($request);
        }

        $signedInAt = $request->session()->get(self::SIGNED_IN_AT);

        if ($user !== null && $signedInAt !== null
            && ($user->sessions_valid_from === null || $signedInAt >= Carbon::parse($user->sessions_valid_from)->getTimestamp())) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() || $request->ajax()) {
            abort(401);
        }

        return redirect()->route('home')->with('error', 'You have been signed out. Please log in again.');
    }

    /** After the page has been sent, in case the scheduler has missed a sync. */
    public function terminate(): void
    {
        app(Members::class)->refreshIfDue();
    }
}
