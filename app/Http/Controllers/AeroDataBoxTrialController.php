<?php

namespace App\Http\Controllers;

use App\Models\AeroDataBoxTrialFlight;
use App\Models\Airports;
use App\Services\AeroDataBoxClient;
use Illuminate\Http\Request;

class AeroDataBoxTrialController extends Controller
{
    public function index(Request $request, AeroDataBoxClient $aeroDataBox)
    {
        $icaos = Airports::whereIn('division', auth()->user()->divisionsFor('view data'))->pluck('icao');

        $totals = AeroDataBoxTrialFlight::whereIn('airport', $icaos)
            ->selectRaw('airport, result, COUNT(*) as flights, MAX(updated_at) as last_check')
            ->groupBy('airport', 'result')
            ->get()
            ->groupBy('airport')
            ->sortKeys();

        // How often a made-up callsign was the one AirLabs had
        $guessed = AeroDataBoxTrialFlight::whereIn('airport', $icaos)
            ->where('callsign_guessed', true)->whereNotNull('callsign')->whereNotNull('airlabs_callsign');
        $guesses = ['all' => (clone $guessed)->count(), 'right' => $guessed->whereColumn('callsign', 'airlabs_callsign')->count()];

        $airport = strtoupper((string) $request->string('airport'));
        $result = (string) $request->string('result');

        $flights = AeroDataBoxTrialFlight::whereIn('airport', $icaos)
            ->when($airport !== '', fn ($q) => $q->where('airport', $airport))
            ->when(isset(AeroDataBoxTrialFlight::RESULTS[$result]), fn ($q) => $q->where('result', $result))
            ->orderByDesc('scheduled_at')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        return view('dashboard.admin.aerodatabox-trial.index', [
            'totals' => $totals,
            'guesses' => $guesses,
            'flights' => $flights,
            'airport' => $airport,
            'result' => $result,
            'results' => AeroDataBoxTrialFlight::RESULTS,
            'usage' => $aeroDataBox->usage(),
            'outOfUnits' => $aeroDataBox->outOfUnits(),
        ]);
    }
}
