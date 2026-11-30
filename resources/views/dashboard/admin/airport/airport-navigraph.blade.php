@extends('layouts.app')

@section('content')

<style>
    .oz-nav-table td, .oz-nav-table th { vertical-align: middle; font-size: 14px; }
    .oz-nav-table input { min-width: 140px; }
    .oz-nav-badge { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
    .oz-nav-current, .oz-nav-exact { background: rgba(40, 167, 69, 0.18); color: #6fdc8c; }
    .oz-nav-normalised { background: rgba(23, 162, 184, 0.18); color: #6fd3e3; }
    .oz-nav-nearest { background: rgba(255, 199, 44, 0.18); color: var(--oz-amber-soft); }
    .oz-nav-none, .oz-nav-warn { background: rgba(220, 53, 69, 0.18); color: #f28b95; }
    .oz-nav-paste { font-family: monospace; font-size: 12px; min-height: 140px; }
    .oz-nav-new tr.is-excluded td { opacity: 0.45; }
    .oz-nav-new input[type=checkbox] { width: 18px; height: 18px; }
    .oz-nav-new input.form-control { min-width: 90px; }
</style>

<h1>Navigraph Names - {{ $airport['name'] }} ({{ $airport['icao'] }})</h1>
<p>
    VATSIM Radar shows OzBays bay status on its Navigraph stands and lets pilots request bays by Navigraph name, so each OzBays bay
    needs the exact Navigraph name of its stand. The name is stored as <code>"Navigraph"</code> on the bay in the airport file.
</p>

<div class="pb-3">
    <a href="{{ route('dashboard.admin.airport.view', $airport['icao']) }}"> <i class="fas fa-arrow-left"></i> Airport Info</a>
</div>

@if($errors->has('names'))
    <div class="alert alert-danger">
        <ul class="mb-0 pl-3">
            @foreach($errors->get('names') as $error)
                @foreach((array) $error as $message)
                    <li>{{ $message }}</li>
                @endforeach
            @endforeach
        </ul>
    </div>
@endif

@if($rows === null)
    <form action="{{ route('dashboard.admin.airport.navigraph.match', $airport['icao']) }}" method="POST">
        @csrf

        <div class="form-group">
            <label for="gates">Navigraph gate list (AMDB)</label>
            <p class="text-muted small mb-2">
                While signed in to VATSIM Radar with Navigraph, open
                <code>hidden_url</code>
                and paste the whole response here. The gates' <code>"name"</code> is used.
            </p>
            <textarea name="gates" id="gates" class="form-control oz-nav-paste @error('gates') is-invalid @enderror" required>{{ old('gates') }}</textarea>
            @error('gates') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        </div>

        <div class="form-group">
            <label for="arinc">ARINC gate list (optional)</label>
            <p class="text-muted small mb-2">
                The same link with <code>layout=0</code>. Only used to flag names the ARINC data doesn't have - the two are usually the same.
            </p>
            <textarea name="arinc" id="arinc" class="form-control oz-nav-paste @error('arinc') is-invalid @enderror">{{ old('arinc') }}</textarea>
            @error('arinc') <div class="invalid-feedback d-block">{{ $message }}</div> @enderror
        </div>

        <div class="custom-control custom-switch mb-3">
            <input type="checkbox" class="custom-control-input" name="create_missing" id="create_missing" value="1" @checked(old('create_missing'))>
            <label class="custom-control-label" for="create_missing">Also find Navigraph stands OzBays doesn't have, and create new bays for them</label>
            <small class="form-text text-muted">You'll be able to untick any you don't want before saving.</small>
        </div>

        <input type="submit" class="btn oz-btn oz-btn-primary" value="Match Bays">
    </form>
@else
    @php
        $labels = [
            'current' => 'Already in file', 'exact' => 'Same name', 'normalised' => 'Similar name',
            'nearest' => 'Nearest stand', 'none' => 'No match',
        ];
        $matched = collect($rows)->whereNotNull('name')->count();
    @endphp

    <p>
        {{ $gateCount }} Navigraph stands read. <strong>{{ $matched }} of {{ count($rows) }}</strong> bays have a suggested name.
        Check the suggestions - especially <em>Nearest stand</em> ones - and fill in or clear any that are wrong.
        Saving takes you to the normal import review, so nothing changes until you confirm it there.
    </p>

    <form action="{{ route('dashboard.admin.airport.navigraph.apply', $airport['icao']) }}" method="POST">
        @csrf

        <datalist id="navigraph-gates">
            @foreach($gateNames as $gateName)
                <option value="{{ $gateName }}">
            @endforeach
        </datalist>

        <table class="table table-hover oz-nav-table">
            <thead>
                <tr>
                    <th>OzBays Bay</th>
                    <th>Navigraph Name</th>
                    <th>How it was matched</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $bayCode => $row)
                    <tr>
                        <td><strong>{{ $bayCode }}</strong></td>
                        <td>
                            <input type="text" class="form-control form-control-sm" name="names[{{ $bayCode }}]" value="{{ $row['name'] }}" list="navigraph-gates" maxlength="32">
                        </td>
                        <td>
                            <span class="oz-nav-badge oz-nav-{{ $row['method'] }}">{{ $labels[$row['method']] }}</span>
                            @if($row['distance'] !== null)
                                <small class="text-muted">{{ $row['distance'] }} m</small>
                            @endif
                        </td>
                        <td>
                            @if($row['duplicate'])
                                <span class="oz-nav-badge oz-nav-warn">Also suggested for another bay</span>
                            @endif
                            @if($row['name'] !== null && ! $row['in_list'])
                                <span class="oz-nav-badge oz-nav-warn">Not in this Navigraph list</span>
                            @endif
                            @if($row['in_arinc'] === false)
                                <span class="oz-nav-badge oz-nav-nearest">Not in ARINC list</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        @if($missing !== null)
            <h3 class="mt-5">New Bays</h3>
            @if($missing === [])
                <p class="text-muted">Every Navigraph stand already has an OzBays bay.</p>
            @else
                <p>
                    <strong>{{ count($missing) }}</strong> Navigraph stands have no OzBays bay. Ticked ones are added as new bays (priority 5, open to
                    all operators and flight types) with their Navigraph name and position. Untick any you don't want, and check the bay code and
                    largest aircraft for each.
                </p>

                <div class="form-inline mb-3">
                    <label class="mr-2" for="new-aircraft-all">Aircraft</label>
                    <input type="text" class="form-control form-control-sm mr-2" id="new-aircraft-all" value="B738" maxlength="60" placeholder="e.g. A320/B738">
                    <button type="button" class="btn btn-sm btn-light mr-3" id="new-aircraft-apply">Set for all ticked</button>
                    <button type="button" class="btn btn-sm btn-light mr-2" data-new-tick="1">Tick all</button>
                    <button type="button" class="btn btn-sm btn-light" data-new-tick="0">Untick all</button>
                </div>

                <table class="table table-hover oz-nav-table oz-nav-new">
                    <thead>
                        <tr>
                            <th>Add</th>
                            <th>Navigraph Stand</th>
                            <th>OzBays Bay Code</th>
                            <th>Aircraft</th>
                            <th>Terminal</th>
                            <th>Position</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($missing as $gate)
                            @php($positioned = $gate['lat'] !== null && $gate['lon'] !== null)
                            <tr class="{{ $positioned && ! $gate['clash'] ? '' : 'is-excluded' }}"
                                data-navigraph="{{ $gate['name'] }}" data-lat="{{ $gate['lat'] }}" data-lon="{{ $gate['lon'] }}">
                                <td><input type="checkbox" class="oz-new-include" aria-label="Add {{ $gate['name'] }}" @checked($positioned && ! $gate['clash']) @disabled(! $positioned)></td>
                                <td><strong>{{ $gate['name'] }}</strong></td>
                                <td>
                                    <input type="text" class="form-control form-control-sm oz-new-bay" value="{{ $gate['bay'] }}" maxlength="32">
                                    @if($gate['clash'])
                                        <span class="oz-nav-badge oz-nav-warn">A bay called {{ $gate['bay'] }} already exists - rename it to add</span>
                                    @endif
                                </td>
                                <td><input type="text" class="form-control form-control-sm oz-new-aircraft" value="B738" maxlength="60"></td>
                                <td><input type="text" class="form-control form-control-sm oz-new-terminal" value="" maxlength="20"></td>
                                <td>
                                    @if($positioned)
                                        <small class="text-muted">{{ number_format($gate['lat'], 6) }}, {{ number_format($gate['lon'], 6) }}</small>
                                    @else
                                        <span class="oz-nav-badge oz-nav-warn">No position in the Navigraph data - can't be added</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif

        {{-- Ticked new bays are sent as one JSON field (keeps big airports under PHP's input limit) --}}
        <input type="hidden" name="new_bays" id="new-bays" value="[]">

        <a href="{{ route('dashboard.admin.airport.navigraph', $airport['icao']) }}" class="btn btn-light">Start Again</a>
        <input type="submit" class="btn oz-btn oz-btn-primary" value="Review Changes">
    </form>

    <script>
        (function () {
            const table = document.querySelector('.oz-nav-new');
            const form = document.getElementById('new-bays').form;

            function rows() {
                return table ? Array.from(table.querySelectorAll('tbody tr')) : [];
            }

            function sync(row) {
                row.classList.toggle('is-excluded', !row.querySelector('.oz-new-include').checked);
            }

            rows().forEach(row => row.querySelector('.oz-new-include').addEventListener('change', () => sync(row)));

            document.querySelectorAll('[data-new-tick]').forEach(button => button.addEventListener('click', () => {
                rows().forEach(row => {
                    const box = row.querySelector('.oz-new-include');
                    if (!box.disabled) box.checked = button.dataset.newTick === '1';
                    sync(row);
                });
            }));

            const applyAll = document.getElementById('new-aircraft-apply');
            if (applyAll) {
                applyAll.addEventListener('click', () => {
                    const value = document.getElementById('new-aircraft-all').value;
                    rows().filter(row => row.querySelector('.oz-new-include').checked)
                        .forEach(row => { row.querySelector('.oz-new-aircraft').value = value; });
                });
            }

            form.addEventListener('submit', () => {
                document.getElementById('new-bays').value = JSON.stringify(
                    rows().filter(row => row.querySelector('.oz-new-include').checked).map(row => ({
                        navigraph: row.dataset.navigraph,
                        lat: row.dataset.lat,
                        lon: row.dataset.lon,
                        bay: row.querySelector('.oz-new-bay').value,
                        aircraft: row.querySelector('.oz-new-aircraft').value,
                        terminal: row.querySelector('.oz-new-terminal').value,
                    }))
                );
            });
        })();
    </script>
@endif

@endsection
