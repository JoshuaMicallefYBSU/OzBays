<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FlightLogs;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /api/v1/pilot-stats?cid=: where one pilot has parked this month and this year (UTC), for the OzSystems bot's
 * /stats, which only shows a member their own. Flights, routes and aircraft come from OzPAX; bays are only known here.
 * Only for whoever holds OZBAYS_BOT_TOKEN, sent as a bearer token; with none set, it is not there at all.
 */
class PilotStatsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('services.bot.token');
        abort_if($token === '', 404);
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);

        $input = $request->validate(['cid' => ['required', 'integer', 'min:1', 'max:99999999']]);

        $now = CarbonImmutable::now('UTC');
        $year = FlightLogs::where('user_id', $input['cid'])
            ->whereNotNull('parked_bay')
            ->where('created_at', '>=', $now->startOfYear())
            ->latest('id')
            ->get(['id', 'arrival', 'assigned_bay', 'parked_bay', 'created_at']);

        return response()->json([
            'month' => $this->period($year->filter(fn (FlightLogs $log) => $log->created_at->gte($now->startOfMonth()))),
            'year' => $this->period($year),
        ]);
    }

    private function period(Collection $logs): array
    {
        $assigned = $logs->whereNotNull('assigned_bay');
        // The most used, or the latest of those used equally
        $top = $logs->groupBy(fn (FlightLogs $log) => $log->arrival.' '.$log->parked_bay)->sortByDesc(fn (Collection $group) => $group->count())->first();

        return [
            'parked' => $logs->count(),
            // Of the times a bay was assigned, how often they parked at it
            'assigned' => $assigned->count(),
            'parked_as_assigned' => $assigned->filter(fn (FlightLogs $log) => $log->assigned_bay === $log->parked_bay)->count(),
            'top_bay' => $top === null ? null
                : ['airport' => $top->first()->arrival, 'bay' => $top->first()->parked_bay, 'times' => $top->count()],
        ];
    }
}
