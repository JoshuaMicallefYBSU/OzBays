@extends('layouts.app')

@section('content')

<style>
    .oz-nav-table td, .oz-nav-table th { vertical-align: middle; font-size: 14px; }
    .oz-nav-table input { min-width: 140px; }
    .oz-nav-badge { font-size: 11px; font-weight: 600; padding: 2px 8px; border-radius: 999px; white-space: nowrap; }
    .oz-nav-current, .oz-nav-exact { background: rgba(40, 167, 69, 0.18); color: #6fdc8c; }
    .oz-nav-normalised, .oz-nav-number { background: rgba(23, 162, 184, 0.18); color: #6fd3e3; }
    .oz-nav-manual { background: rgba(111, 66, 193, 0.25); color: #c9a9ff; }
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
            'current' => 'Already in file', 'exact' => 'Same name', 'normalised' => 'Similar name', 'number' => 'Same number',
            'nearest' => 'Nearest stand', 'none' => 'No match',
        ];
        $matched = collect($rows)->whereNotNull('name')->count();
    @endphp

    <p>
        {{ $gateCount }} Navigraph stands read. <strong>{{ $matched }} of {{ count($rows) }}</strong> bays have a suggested name.
        Check the suggestions - especially <em>Nearest stand</em> ones - and fill in or clear any that are wrong.
        Where stands share a name (e.g. an international and a domestic "1"), a bay always uses the one closest to it.
        Saving takes you to the normal import review, so nothing changes until you confirm it there.
    </p>

    <form action="{{ route('dashboard.admin.airport.navigraph.apply', $airport['icao']) }}" method="POST">
        @csrf

        <datalist id="navigraph-gates">
            @foreach($gateNames as $index => $gateName)
                <option value="{{ $gateName }}" @if($gateLabels[$index]) label="{{ $gateName }} - {{ $gateLabels[$index] }}" @endif>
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
                    <tr class="oz-nav-row" data-bay="{{ $bayCode }}" data-current="{{ $bays[$bayCode]['current'] }}"
                        data-lat="{{ $bays[$bayCode]['lat'] }}" data-lon="{{ $bays[$bayCode]['lon'] }}">
                        <td><strong>{{ $bayCode }}</strong></td>
                        <td>
                            <input type="text" class="form-control form-control-sm" name="names[{{ $bayCode }}]" value="{{ $row['name'] }}" list="navigraph-gates" maxlength="32">
                        </td>
                        <td class="oz-nav-how">
                            <span class="oz-nav-badge oz-nav-{{ $row['method'] }}">{{ $labels[$row['method']] }}</span>
                            @if($row['distance'] !== null)
                                <small class="text-muted">{{ $row['distance'] }} m</small>
                            @endif
                        </td>
                        <td class="oz-nav-notes">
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
                                data-navigraph="{{ $gate['name'] }}" data-gate="{{ $gate['gate'] }}" data-lat="{{ $gate['lat'] }}" data-lon="{{ $gate['lon'] }}">
                                <td><input type="checkbox" class="oz-new-include" aria-label="Add {{ $gate['name'] }}" @checked($positioned && ! $gate['clash']) @disabled(! $positioned)></td>
                                <td>
                                    <strong>{{ $gate['name'] }}</strong>
                                    @if($gateLabels[$gate['gate']])
                                        <small class="text-muted">{{ $gateLabels[$gate['gate']] }}</small>
                                    @endif
                                    <span class="oz-nav-badge oz-nav-warn oz-new-used d-none"></span>
                                </td>
                                <td>
                                    <input type="text" class="form-control form-control-sm oz-new-bay" value="{{ $gate['bay'] }}" maxlength="32">
                                    @if($gate['clash'])
                                        <span class="oz-nav-badge oz-nav-warn">The code {{ $gate['bay'] }} is already used - rename it to add</span>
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

            // ---------- Re-check every bay whenever a name is changed ----------
            const check = @json($checkData);
            const labels = @json($labels);
            labels.manual = 'Chosen by hand';

            const key = name => name.trim().toUpperCase();
            const gates = new Map(); // name -> every stand with that name
            check.gates.forEach((gate, index) => {
                const list = gates.get(key(gate.name)) || [];
                gates.set(key(gate.name), list.concat(Object.assign({ index: index }, gate)));
            });
            const arinc = check.arinc === null ? null : new Set(check.arinc.map(key));
            const bayRows = Array.from(document.querySelectorAll('.oz-nav-row'));

            // Same rules as NavigraphMatcher::normalise
            function normalise(name) {
                return name.toUpperCase()
                    .replace(/^(BAY|STAND|GATE|PARKING|PARK|STD)\s*/, '')
                    .replace(/[^A-Z0-9]/g, '')
                    .replace(/(^|[^0-9])0+(?=[0-9])/g, '$1');
            }

            // Metres from a bay row to a stand, or to another bay row
            function metres(row, point) {
                if (!point || point.lat === null || point.lon === null || point.lat === '' || point.lon === ''
                    || row.dataset.lat === '' || row.dataset.lon === '') return null;
                const rad = Math.PI / 180;
                const lat = Number(row.dataset.lat), lon = Number(row.dataset.lon);
                const lat2 = Number(point.lat), lon2 = Number(point.lon);
                const a = Math.sin((lat2 - lat) * rad / 2) ** 2
                    + Math.cos(lat * rad) * Math.cos(lat2 * rad) * Math.sin((lon2 - lon) * rad / 2) ** 2;
                return Math.round(6371000 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a)));
            }

            // The stand a bay gets for a name - the closest one when several share it
            function standFor(row, name) {
                let best = null, bestMetres = null;
                (gates.get(name) || []).forEach(gate => {
                    const distance = metres(row, gate);
                    if (best === null || (distance !== null && (bestMetres === null || distance < bestMetres))) {
                        best = gate;
                        bestMetres = distance;
                    }
                });
                return best;
            }

            function badge(type, text) {
                const node = document.createElement('span');
                node.className = 'oz-nav-badge oz-nav-' + type;
                node.textContent = text;
                return node;
            }

            // New bay codes can't repeat - a problem here would otherwise only show after the form is sent
            function checkCodes() {
                const taken = new Map();
                bayRows.forEach(row => taken.set(key(row.dataset.bay), 1));
                const ticked = rows().filter(row => row.querySelector('.oz-new-include').checked);
                ticked.forEach(row => {
                    const code = key(row.querySelector('.oz-new-bay').value);
                    taken.set(code, (taken.get(code) || 0) + 1);
                });
                rows().forEach(row => {
                    const input = row.querySelector('.oz-new-bay');
                    const clash = ticked.includes(row) && taken.get(key(input.value)) > 1;
                    input.setCustomValidity(clash ? 'The code ' + key(input.value) + ' is already used - choose another' : '');
                });
            }

            rows().forEach(row => {
                row.querySelector('.oz-new-include').addEventListener('change', checkCodes);
                row.querySelector('.oz-new-bay').addEventListener('input', checkCodes);
            });

            function recheck() {
                const picks = bayRows.map(row => {
                    const name = key(row.querySelector('input').value);
                    return { row: row, bay: row.dataset.bay, name: name, gate: standFor(row, name) };
                });

                // Bays using the same stand, or the same name too close together to tell apart
                function conflicts(pick) {
                    if (!pick.name) return [];
                    return picks.filter(other => {
                        if (other === pick || other.name !== pick.name) return false;
                        if ((pick.gate && pick.gate.index) === (other.gate && other.gate.index)) return true;
                        const apart = metres(pick.row, other.row.dataset);
                        return apart === null || apart <= check.sameNameMetres;
                    }).map(other => other.bay);
                }

                picks.forEach(pick => {
                    const row = pick.row, name = pick.name, gate = pick.gate;
                    const input = row.querySelector('input');
                    const distance = metres(row, gate);

                    let method = 'manual';
                    if (!name) method = 'none';
                    else if (name === key(row.dataset.current)) method = 'current';
                    else if (name === key(row.dataset.bay)) method = 'exact';
                    else if (normalise(name) === normalise(row.dataset.bay)) method = 'normalised';
                    else if (name === row.dataset.suggested && row.dataset.method) method = row.dataset.method;

                    const how = row.querySelector('.oz-nav-how');
                    how.replaceChildren(badge(method, labels[method]));
                    if (distance !== null && ['manual', 'nearest', 'number'].includes(method)) {
                        const small = document.createElement('small');
                        small.className = 'text-muted';
                        small.textContent = ' ' + (distance < 1000 ? distance + ' m' : (distance / 1000).toFixed(1) + ' km');
                        how.appendChild(small);
                    }

                    const others = conflicts(pick);
                    const notes = [];
                    if (others.length) notes.push(badge('warn', 'Also used for ' + others.join(', ')));
                    if (name && !gate) notes.push(badge('warn', 'Not in this Navigraph list'));
                    if (method === 'manual' && distance !== null && distance > check.nearestMetres * 3) notes.push(badge('warn', 'Far from this bay'));
                    if (name && arinc !== null && !arinc.has(name)) notes.push(badge('nearest', 'Not in ARINC list'));
                    row.querySelector('.oz-nav-notes').replaceChildren(...notes);

                    // The import refuses repeated names, so stop it here rather than losing the edits
                    input.setCustomValidity(others.length ? 'This Navigraph name is also used for ' + others.join(', ') : '');
                });

                // A stand now given to an existing bay can't also become a new bay
                rows().forEach(row => {
                    const box = row.querySelector('.oz-new-include');
                    const note = row.querySelector('.oz-new-used');
                    const usedBy = picks.filter(pick => pick.gate && String(pick.gate.index) === row.dataset.gate).map(pick => pick.bay);

                    if (usedBy.length) {
                        if (!('wasTicked' in row.dataset)) row.dataset.wasTicked = box.checked ? '1' : '';
                        box.checked = false;
                        box.disabled = true;
                        note.textContent = 'Now used for ' + usedBy.join(', ');
                    } else if ('wasTicked' in row.dataset) {
                        box.disabled = row.dataset.lat === '' || row.dataset.lon === '';
                        box.checked = row.dataset.wasTicked === '1';
                        delete row.dataset.wasTicked;
                    }
                    note.classList.toggle('d-none', !usedBy.length);
                    sync(row);
                });

                checkCodes();
            }

            bayRows.forEach(row => {
                const input = row.querySelector('input');
                row.dataset.suggested = key(input.defaultValue);
                const shown = row.querySelector('.oz-nav-how .oz-nav-badge').classList;
                row.dataset.method = ['number', 'nearest'].find(method => shown.contains('oz-nav-' + method)) || '';
                input.addEventListener('input', recheck);
                input.addEventListener('change', recheck);
            });
            recheck();

            document.querySelectorAll('[data-new-tick]').forEach(button => button.addEventListener('click', () => {
                rows().forEach(row => {
                    const box = row.querySelector('.oz-new-include');
                    if (!box.disabled) box.checked = button.dataset.newTick === '1';
                    sync(row);
                });
                checkCodes();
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
