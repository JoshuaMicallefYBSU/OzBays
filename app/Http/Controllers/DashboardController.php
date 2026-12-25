<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Support\DonutChart;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use App\Models\Airline;
use App\Models\Airports;
use App\Models\FlightLogs;
use App\Models\Bays;
use App\Models\MissingAircraftType;
use App\Services\AirportImporter;
use App\Services\NavigraphMatcher;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        // Paged in the browser so the table can fill its card - capped so a long history doesn't bloat the page
        $flightLogs = FlightLogs::where('user_id', $userId)
            ->with('airlineInfo')
            ->latest('id')
            ->limit(500)
            ->get();

        $aircraftChart = DonutChart::slices(
            FlightLogs::where('user_id', $userId)->whereNotNull('aircraft')
                ->selectRaw('aircraft as label, count(*) as total')->groupBy('aircraft')->pluck('total', 'label')
        );

        $airlineCounts = FlightLogs::where('user_id', $userId)->whereNotNull('airline')
            ->selectRaw('airline as label, count(*) as total')->groupBy('airline')->pluck('total', 'label');
        $airlineNames = Airline::whereIn('icao', $airlineCounts->keys())->pluck('name', 'icao');
        $airlineChart = DonutChart::slices($airlineCounts, $airlineNames);

        $nonAirlineFlights = FlightLogs::where('user_id', $userId)->whereNull('airline')->count();

        return view('dashboard.index', compact('flightLogs', 'aircraftChart', 'airlineChart', 'nonAirlineFlights'));
    }


    ################## ADMIN SECTION
    public function airportList()
    {
        $airports = Airports::whereIn('division', auth()->user()->divisionsFor('view data'))->withCount('allBays')->get();

        return view('dashboard.admin.airport.airport-list', compact('airports'));
    }

    // The airport, or null when there isn't one. Stops anyone who can't do this in the airport's division.
    private function findAirport(string $ability, ?string $icao): ?Airports
    {
        $airport = Airports::where('icao', strtoupper((string) $icao))->first();
        if ($airport !== null) {
            Gate::authorize($ability, $airport);
        }

        return $airport;
    }

    // Why this person can't import this file, if they can't: it has to be for a division of theirs, and so does the
    // airport it would replace
    private function importProblem(array $airport): ?string
    {
        $division = $airport['division'] ?? null;
        if ($division === null) {
            return '"division" is missing. It must be one of: '.implode(', ', array_keys(config('divisions.names'))).'.';
        }

        $current = Airports::where('icao', $airport['icao'])->value('division');
        foreach (array_unique(array_filter([$current, $division])) as $needed) {
            if (! auth()->user()->holdsIn('import airports', $needed)) {
                return "{$airport['icao']} is in the {$needed} division, which you can't import airports for.";
            }
        }

        return null;
    }

    // New Airport Importer
    public function airportImport()
    {
        return view('dashboard.admin.airport.airport-import');
    }

    public function airportImportStore(Request $request, AirportImporter $importer)
    {
        $request->validate([
            'airport_file' => 'required|file|max:5120',
        ]);

        $airport = json_decode(file_get_contents($request->file('airport_file')->getRealPath()), true);

        $errors = $importer->validate($airport);
        if (!empty($errors)) {
            return back()->withErrors(['airport_file' => $errors]);
        }
        if ($problem = $this->importProblem($airport)) {
            return back()->withErrors(['airport_file' => [$problem]]);
        }

        // Nothing changes yet - the upload is held until the changes have been reviewed and confirmed
        $this->clearOldPendingImports();
        $token = (string) Str::uuid();
        File::ensureDirectoryExists($this->pendingImportDirectory());
        File::put($this->pendingImportPath($token), json_encode($airport));
        $request->session()->put("airport_import.{$token}", $airport['icao']);

        return redirect()->route('dashboard.admin.airport.import.review', $token);
    }

    public function airportImportReview(Request $request, AirportImporter $importer, string $token)
    {
        $airport = $this->pendingImport($request, $token);
        if ($airport === null) {
            return redirect()->route('dashboard.admin.airport.import')->withErrors(['airport_file' => ['That upload has expired - please upload the file again.']]);
        }

        if ($problem = $this->importProblem($airport)) {
            return redirect()->route('dashboard.admin.airport.import')->withErrors(['airport_file' => [$problem]]);
        }

        $diff = $importer->diff($airport);
        $hasChanges = $diff['new'] || $diff['airport'] || $diff['added'] || $diff['changed'] || $diff['removed'];

        return view('dashboard.admin.airport.airport-import-review', compact('airport', 'diff', 'hasChanges', 'token'));
    }

    public function airportImportConfirm(Request $request, AirportImporter $importer, string $token)
    {
        $airport = $this->pendingImport($request, $token);
        if ($airport === null) {
            return redirect()->route('dashboard.admin.airport.import')->withErrors(['airport_file' => ['That upload has expired - please upload the file again.']]);
        }

        // Again, as the airport or their roles could have changed since the upload
        if ($problem = $this->importProblem($airport)) {
            return redirect()->route('dashboard.admin.airport.import')->withErrors(['airport_file' => [$problem]]);
        }

        $diff = $importer->diff($airport);
        $icao = $airport['icao'];

        // Replace the site file (kept in sync hourly by AerodromeUpdates) and apply it now
        File::ensureDirectoryExists(AirportImporter::directory());
        File::put(AirportImporter::directory().'/'.$icao.'.json', json_encode($airport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        $importer->import($airport);

        File::delete($this->pendingImportPath($token));
        $request->session()->forget("airport_import.{$token}");

        $message = $diff['new']
            ? "{$airport['name']} ({$icao}) imported with ".count($airport['parking']).' bays!'
            : "{$airport['name']} ({$icao}) updated - ".count($diff['added']).' bays added, '.count($diff['changed']).' changed, '.count($diff['removed']).' removed.';

        return redirect()->route('dashboard.admin.airport.view', $icao)->with('success', $message)->with('airport_file_updated', true);
    }

    // ---------- Navigraph stand names (VATSIM Radar matches OzBays bays on them) ----------

    public function airportNavigraph(string $icao)
    {
        $airport = $this->siteAirportFile($icao);
        if ($airport === null) {
            return $this->noSiteFile($icao);
        }

        return view('dashboard.admin.airport.airport-navigraph', ['airport' => $airport, 'rows' => null, 'gateCount' => 0]);
    }

    // Suggest a Navigraph name for every bay from the pasted gate list(s)
    public function airportNavigraphMatch(Request $request, NavigraphMatcher $matcher, string $icao)
    {
        $airport = $this->siteAirportFile($icao);
        if ($airport === null) {
            return $this->noSiteFile($icao);
        }

        $request->validate([
            'gates' => 'required|string|max:5000000',
            'arinc' => 'nullable|string|max:5000000',
        ]);

        $gates = $matcher->parseGates($request->input('gates'));
        if ($gates === null) {
            return back()->withInput()->withErrors(['gates' => 'No gate list was found in that JSON. Paste the whole response from the layout=1 link.']);
        }

        $arinc = null;
        if (filled($request->input('arinc'))) {
            $arinc = $matcher->parseGates($request->input('arinc'));
            if ($arinc === null) {
                return back()->withInput()->withErrors(['arinc' => 'No gate list was found in the ARINC JSON.']);
            }
        }

        $bays = [];
        foreach ($airport['parking'] as $bayCode => $bay) {
            $bays[(string) $bayCode] = ['lat' => $bay['lat'] ?? null, 'lon' => $bay['lon'] ?? null, 'current' => $bay['Navigraph'] ?? null, 'type' => $bay['Type'] ?? null];
        }

        // Dropdown order - 1, 2, 7, 7A, 8, 10, then letters
        usort($gates, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $rows = $matcher->match($bays, $gates, $arinc);
        uksort($rows, 'strnatcasecmp');

        // Optionally offer every Navigraph stand without an OzBays bay as a new bay
        $missing = $request->boolean('create_missing') ? $matcher->unmatchedGates($rows, $gates, array_keys($airport['parking'])) : null;

        return view('dashboard.admin.airport.airport-navigraph', [
            'airport' => $airport,
            'rows' => $rows,
            'gateCount' => count($gates),
            'gateNames' => array_column($gates, 'name'),
            'gateLabels' => $matcher->gateLabels($gates, $bays),
            // Lets the page re-check a bay as soon as a different stand is chosen
            'checkData' => [
                'gates' => $gates,
                'arinc' => $arinc === null ? null : array_column($arinc, 'name'),
                'nearestMetres' => NavigraphMatcher::NEAREST_METRES,
            ],
            'bays' => $bays,
            'missing' => $missing,
        ]);
    }

    // Write the chosen names into the airport file - through the normal import review, so nothing changes until confirmed
    public function airportNavigraphApply(Request $request, AirportImporter $importer, string $icao)
    {
        $airport = $this->siteAirportFile($icao);
        if ($airport === null) {
            return $this->noSiteFile($icao);
        }

        $data = $request->validate([
            'names' => 'present|array',
            'names.*' => 'nullable|string|max:32',
            'new_bays' => 'nullable|json',
        ]);
        $names = $data['names'];

        foreach ($airport['parking'] as $bayCode => $bay) {
            $name = trim((string) ($names[(string) $bayCode] ?? ''));

            if ($name === '') {
                unset($airport['parking'][$bayCode]['Navigraph']);
            } else {
                $airport['parking'][$bayCode]['Navigraph'] = $name;
            }
        }

        // New bays for Navigraph stands OzBays didn't have (only the ones left ticked are sent)
        $errors = [];
        foreach ((array) json_decode($data['new_bays'] ?? '[]', true) as $new) {
            $code = strtoupper(trim((string) ($new['bay'] ?? '')));
            $navigraph = trim((string) ($new['navigraph'] ?? ''));
            $label = $navigraph !== '' ? "Navigraph stand {$navigraph}" : 'A new bay';

            if ($code === '' || strlen($code) > 32 || ! preg_match('/^[A-Z0-9\-]+$/', $code)) {
                $errors[] = "{$label} needs a bay code (letters, numbers and - only).";
                continue;
            }
            if (collect(array_keys($airport['parking']))->contains(fn ($existing) => strtoupper((string) $existing) === $code)) {
                $errors[] = "{$label}: a bay called {$code} already exists.";
                continue;
            }
            if (trim((string) ($new['aircraft'] ?? '')) === '' || ! is_numeric($new['lat'] ?? null) || ! is_numeric($new['lon'] ?? null)) {
                $errors[] = "Bay {$code} needs an aircraft type and a position.";
                continue;
            }

            $airport['parking'][$code] = [
                'lat' => (float) $new['lat'],
                'lon' => (float) $new['lon'],
                'Operator' => null,
                'Terminal' => trim((string) ($new['terminal'] ?? '')) ?: null,
                'AC' => strtoupper(trim((string) $new['aircraft'])),
                'Type' => null,
                'Priority' => 5,
                'Navigraph' => $navigraph !== '' ? $navigraph : null,
            ];
        }

        $errors = array_merge($errors, $importer->validate($airport));
        if (! empty($errors)) {
            return redirect()->route('dashboard.admin.airport.navigraph', $airport['icao'])->withErrors(['names' => $errors]);
        }

        $this->clearOldPendingImports();
        $token = (string) Str::uuid();
        File::ensureDirectoryExists($this->pendingImportDirectory());
        File::put($this->pendingImportPath($token), json_encode($airport));
        $request->session()->put("airport_import.{$token}", $airport['icao']);

        return redirect()->route('dashboard.admin.airport.import.review', $token);
    }

    // The airport's file as it is on the site now - to put back on GitHub
    public function airportDownload(string $icao)
    {
        $icao = strtoupper($icao);
        if ($this->siteAirportFile($icao) === null) {
            return $this->noSiteFile($icao);
        }

        // As it is, unless it is from before divisions - without one it couldn't be uploaded again
        $path = AirportImporter::directory().'/'.$icao.'.json';
        if (isset(json_decode(File::get($path), true)['division'])) {
            return response()->download($path, $icao.'.json', ['Content-Type' => 'application/json']);
        }

        $json = json_encode($this->siteAirportFile($icao), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        return response()->streamDownload(fn () => print($json), $icao.'.json', ['Content-Type' => 'application/json']);
    }

    // The airport's file as uploaded to the site, or null when there isn't one. Only for those who can import it.
    private function siteAirportFile(string $icao): ?array
    {
        $icao = strtoupper($icao);
        $path = AirportImporter::directory().'/'.$icao.'.json';

        if (! preg_match('/^[A-Z]{4}$/', $icao) || ! File::exists($path)) {
            return null;
        }

        $division = $this->findAirport('import airports', $icao)?->division;
        $airport = json_decode(File::get($path), true);
        if (! is_array($airport) || empty($airport['parking'])) {
            return null;
        }

        // In a division the site doesn't have it in yet, if someone put the file there by hand
        $airport += ['division' => $division];
        abort_unless(auth()->user()->holdsIn('import airports', $airport['division']), 403);

        return $airport;
    }

    private function noSiteFile(string $icao)
    {
        return redirect()->route('dashboard.admin.airport.import')
            ->withErrors(['airport_file' => ['There is no airport file on the site for '.strtoupper($icao).' yet - import it first, then add Navigraph names.']]);
    }

    private function pendingImportDirectory(): string
    {
        return storage_path('app/airport-imports');
    }

    private function pendingImportPath(string $token): string
    {
        return $this->pendingImportDirectory().'/'.$token.'.json';
    }

    // The held upload - only for the user who uploaded it
    private function pendingImport(Request $request, string $token): ?array
    {
        if (! Str::isUuid($token) || ! $request->session()->has("airport_import.{$token}") || ! File::exists($this->pendingImportPath($token))) {
            return null;
        }

        return json_decode(File::get($this->pendingImportPath($token)), true);
    }

    // Uploads that were never confirmed
    private function clearOldPendingImports(): void
    {
        foreach (File::glob($this->pendingImportDirectory().'/*.json') ?: [] as $file) {
            if (File::lastModified($file) < now()->subDay()->getTimestamp()) {
                File::delete($file);
            }
        }
    }

    public function airportView($icao)
    {
        $airport = $this->findAirport('view data', $icao);

        if($airport == null){
            return redirect()->route('dashboard.admin.airport.all')->with('error', 'No airport definition has been made for '.$icao.'. Please select from the below airport options.');
        }

        $hasSiteFile = File::exists(AirportImporter::directory().'/'.$airport->icao.'.json');

        return view('dashboard.admin.airport.airport-view', compact('airport', 'hasSiteFile'));
    }

    public function bayView($icao, $bay_url)
    {
        $airport = $this->findAirport('view data', $icao);
        $bay = $airport ? Bays::where('bay', $bay_url)->where('airport', $airport->icao)->first() : null;

        if($bay == null){
            return redirect()->route('dashboard.admin.airport.view', [$icao])->with('error', 'Bay '.$bay_url.' does not exist at '.$icao.'. Please select from the below bay options.');
        }

        return view('dashboard.admin.airport.bay-view', compact('bay'));
    }

    // Disable Airport Function
    // Permanently remove an airport - the ICAO has to be typed out to confirm
    public function deleteAirport(Request $request, AirportImporter $importer, string $icao)
    {
        $airport = $this->findAirport('delete airports', $icao);
        if ($airport === null) {
            return redirect()->route('dashboard.admin.airport.all')->with('error', $icao.' does not exist.');
        }

        if (strtoupper(trim((string) $request->input('confirm_icao'))) !== $airport->icao) {
            return back()->with('error', 'Type '.$airport->icao.' to confirm deleting the airport.');
        }

        $importer->delete($airport->icao);

        return redirect()->route('dashboard.admin.airport.all')->with('success', $airport->name.' ('.$airport->icao.') and all of its bays have been deleted.');
    }

    public function disableAirport(Request $request)
    {
        $airport = $this->findAirport('update status', $request->icao) ?? abort(404);

        $airport->status = 'testing';
        $airport->save();

        return back()->with('success', 'Airport has successfully been disabled!');
    }

    // Activate Airport Function
    public function activateAirport(Request $request)
    {
        $airport = $this->findAirport('update status', $request->icao) ?? abort(404);

        $airport->status = 'active';
        $airport->save();

        return back()->with('success', 'Airport has successfully been activated! - YeeHaw!!!!');
    }

    // Disable Airport Function
    public function disableLiveAirport(Request $request)
    {
        $airport = $this->findAirport('update status', $request->icao) ?? abort(404);

        $airport->live_bays = 0;
        $airport->save();

        return back()->with('success', 'Airport Live Bay has successfully been disabled!');
    }

    // Activate Airport Function
    public function activateLiveAirport(Request $request)
    {
        $airport = $this->findAirport('update status', $request->icao) ?? abort(404);

        $airport->live_bays = 1;
        $airport->save();

        return back()->with('success', 'Airport Live Bay has successfully been activated! - YeeHaw!!!!');
    }

    // Aircraft.json view
    public function aircraftList()
    {
            $path = public_path('config/aircraft.json');

        if (!File::exists($path)) {
            abort(404, 'aircraft.json not found.');
        }

        $raw = json_decode(File::get($path), true);

        if (!is_array($raw)) {
            abort(500, 'aircraft.json is not valid JSON.');
        }

        $groups = [];

        foreach ($raw as $key => $value) {
            // Ignore AllocationInfo_General, AllocationInfo_General2, etc
            if (str_starts_with($key, 'AllocationInfo_General')) {
                continue;
            }

            // If this key is an AllocationInfo_* description, attach it to the group
            if (str_starts_with($key, 'AllocationInfo_')) {
                $groupKey = substr($key, strlen('AllocationInfo_')); // e.g. GA, 1, 2, etc

                // Only store description if it's not General* (already skipped above)
                $groups[$groupKey] ??= [
                    'key' => $groupKey,
                    'description' => null,
                    'aircraft' => [],
                ];

                $groups[$groupKey]['description'] = is_string($value) ? $value : null;
                continue;
            }

            // Otherwise: if it's an array, it's the aircraft list for that group key
            if (is_array($value)) {
                $groups[$key] ??= [
                    'key' => $key,
                    'description' => null,
                    'aircraft' => [],
                ];

                $groups[$key]['aircraft'] = $value;
            }
        }

        // Optional: sort groups nicely (GA first, then numeric)
        uksort($groups, function ($a, $b) {
            if ($a === 'GA') return -1;
            if ($b === 'GA') return 1;

            $aNum = ctype_digit((string)$a);
            $bNum = ctype_digit((string)$b);

            if ($aNum && $bNum) return (int)$a <=> (int)$b;
            if ($aNum) return -1;
            if ($bNum) return 1;

            return strcmp((string)$a, (string)$b);
        });

        $missingTypes = MissingAircraftType::orderByDesc('count')->get();

        return view('dashboard.admin.aircraft.index', [
            'groups' => $groups,
            'missingTypes' => $missingTypes,
        ]);
    }
}
