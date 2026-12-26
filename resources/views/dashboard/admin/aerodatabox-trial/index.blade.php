@extends('layouts.app')

@section('content')
    <div class="oz-section-title"><i class="fa fa-balance-scale"></i> AeroDataBox Trial</div>
    <p>Real-world arrival gates from AeroDataBox next to the ones AirLabs had 2 minutes earlier. This is only a comparison: bay assignments still use AirLabs. Each flight shows the last check before it was due, and is deleted after 30 days.</p>

    @if($usage)
        <p>
            AeroDataBox units left: <b>{{ $usage['remaining'] }}</b> of {{ $usage['limit'] }}, resetting {{ \Carbon\Carbon::createFromTimestamp($usage['resets_at'])->format('d/m/Y H:i') }}z.
            @if($outOfUnits)<b>The trial is paused until then.</b>@endif
        </p>
    @endif

    @if($totals->isEmpty())
        <div class="oz-card-dark"><p class="mb-0">No flights have been compared yet.</p></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover" style="text-align: center">
                <thead>
                    <tr>
                        <th scope="col">Airport</th>
                        <th scope="col">Flights</th>
                        @foreach($results as $label)<th scope="col">{{ $label }}</th>@endforeach
                        <th scope="col">No AirLabs data</th>
                        <th scope="col">Last Check</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($totals as $icao => $rows)
                        @php($counts = $rows->pluck('flights', 'result'))
                        <tr>
                            <td><a href="{{ route('dashboard.admin.aerodatabox-trial', ['airport' => $icao]) }}">{{ $icao }}</a></td>
                            <td>{{ $rows->sum('flights') }}</td>
                            @foreach($results as $key => $label)
                                <td><a href="{{ route('dashboard.admin.aerodatabox-trial', ['airport' => $icao, 'result' => $key]) }}">{{ $counts[$key] ?? 0 }}</a></td>
                            @endforeach
                            <td>{{ $counts[''] ?? 0 }}</td>
                            <td>{{ \Carbon\Carbon::parse($rows->max('last_check'))->format('d/m/Y H:i') }}z</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if($guesses['all'] > 0)
            <p>AeroDataBox leaves out the callsign for most flights that haven't departed, so OzBays makes one from the flight number. <b>{{ $guesses['right'] }} of {{ $guesses['all'] }}</b> matched AirLabs' callsign.</p>
        @endif

        <form action="{{ route('dashboard.admin.aerodatabox-trial') }}" method="GET" class="form-inline mb-3">
            <select name="airport" class="form-control mr-2" aria-label="Airport">
                <option value="">All airports</option>
                @foreach($totals->keys() as $icao)<option value="{{ $icao }}" @selected($icao === $airport)>{{ $icao }}</option>@endforeach
            </select>
            <select name="result" class="form-control mr-2" aria-label="Result">
                <option value="">All results</option>
                @foreach($results as $key => $label)<option value="{{ $key }}" @selected($key === $result)>{{ $label }}</option>@endforeach
            </select>
            <button type="submit" class="btn oz-btn oz-btn-primary mr-2"><i class="fa fa-filter"></i> Filter</button>
            @if($airport !== '' || $result !== '')
                <a href="{{ route('dashboard.admin.aerodatabox-trial') }}" class="btn oz-btn oz-btn-ghost">Clear</a>
            @endif
        </form>

        @if($flights->isEmpty())
            <div class="oz-card-dark"><p class="mb-0">No flights match that.</p></div>
        @else
            <div class="table-responsive">
                <table class="table table-hover" style="text-align: center">
                    <thead>
                        <tr>
                            <th scope="col">Due</th>
                            <th scope="col">Flight</th>
                            <th scope="col">Callsign</th>
                            <th scope="col">Route</th>
                            <th scope="col">AeroDataBox</th>
                            <th scope="col">AirLabs</th>
                            <th scope="col">Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($flights as $flight)
                            <tr>
                                <td>{{ $flight->scheduled_at->format('d/m H:i') }}z</td>
                                <td>{{ $flight->flight_number }}</td>
                                <td>{{ $flight->callsign ?? '-' }}@if($flight->callsign && $flight->callsign_guessed) <small>(guessed)</small>@endif</td>
                                <td>{{ $flight->departure ?? '?' }} - {{ $flight->airport }}</td>
                                @foreach(['', 'airlabs_'] as $source)
                                    <td>
                                        @if($flight->{$source.'gate'})
                                            Gate {{ $flight->{$source.'gate'} }}@if($flight->{$source.'terminal'}), T{{ $flight->{$source.'terminal'} }}@endif
                                            <br><small>{{ $flight->{$source.'bay'} ? 'Bay '.$flight->{$source.'bay'} : 'No single bay' }}</small>
                                        @else
                                            -
                                        @endif
                                    </td>
                                @endforeach
                                <td>{{ $results[$flight->result] ?? 'No AirLabs data' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{ $flights->links('pagination::bootstrap-4') }}
        @endif
    @endif
@endsection
