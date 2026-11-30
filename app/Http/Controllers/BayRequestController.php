<?php

namespace App\Http\Controllers;

use App\Models\BayRequest;
use App\Services\BayRequestManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dashboard "Request a Bay" section - a pilot flying into an OzBays airport picks up to 3 bays, in order.
 * BayAllocation tries them (first choice first) ahead of the real-world bay when it assigns the flight.
 * The same list can also be set from VATSIM Radar (Api\RadarController).
 */
class BayRequestController extends Controller
{
    public function __construct(private BayRequestManager $requests)
    {
    }

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->requests->dashboardState($request->user()->isFlying));
    }

    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bays' => 'present|array|max:'.BayRequest::MAX_REQUESTS,
            'bays.*' => 'integer|distinct',
        ]);

        $flight = $request->user()->isFlying;
        $error = $this->requests->save($flight, $data['bays'], BayRequest::SOURCE_DASHBOARD);

        return response()->json(
            ($error ? ['message' => $error['message']] : []) + $this->requests->dashboardState($flight),
            $error ? 422 : 200
        );
    }
}
