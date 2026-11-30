<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * VATSIM Radar back2back integration - requests must carry "Authorization: Bearer <RADAR_API_TOKEN>".
 * With no token configured every request is refused.
 */
class RadarToken
{
    public function handle(Request $request, Closure $next): Response
    {
        // Always answer in JSON - validation errors included
        $request->headers->set('Accept', 'application/json');

        $expected = (string) config('services.radar.token');
        $given = (string) $request->bearerToken();

        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'unauthorized', 'message' => 'A valid API token is required.'], 401);
        }

        return $next($request);
    }
}
