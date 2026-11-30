@extends('layouts.app')

@section('content')

<style>
    .oz-api h4 { margin-top: 32px; }
    .oz-api h5 { margin-top: 22px; }
    .oz-api .oz-method { font-family: monospace; font-weight: 700; padding: 2px 8px; border-radius: 4px; margin-right: 6px; font-size: 13px; }
    .oz-api .oz-get { background: rgba(23, 162, 184, 0.2); color: #6fd3e3; }
    .oz-api .oz-put { background: rgba(255, 199, 44, 0.2); color: var(--oz-amber-soft); }
    .oz-api .oz-delete { background: rgba(220, 53, 69, 0.2); color: #f28b95; }
    .oz-api table td, .oz-api table th { font-size: 14px; vertical-align: top; }
</style>

@php
    $base = url('/api/v1/radar');

    $flights = ['flights' => ['VOZ123' => [
        'callsign' => 'VOZ123', 'cid' => 1234567, 'departure' => 'YMML', 'arrival' => 'YSSY', 'aircraft' => 'B738',
        'type' => 'DOM', 'status' => 'On Approach', 'distance' => 80, 'eibt' => '2026-11-26T09:41:00+00:00',
        'assigned_bay' => ['bay' => 'D57A', 'navigraph' => '57A', 'name' => 'Domestic 57A (D57A)', 'lat' => -33.9351, 'lon' => 151.1763],
    ]]];

    $bays = ['airports' => ['YSSY' => [
        ['bay' => 'D57A', 'navigraph' => '57A', 'lat' => -33.9351, 'lon' => 151.1763, 'status' => 'reserved', 'callsign' => 'VOZ123', 'arrival' => [
            'callsign' => 'VOZ123', 'aircraft' => 'B738', 'departure' => 'YMML', 'eibt' => '2026-11-26T09:41:00+00:00',
        ]],
        ['bay' => 'D58', 'navigraph' => '58', 'lat' => -33.9359, 'lon' => 151.1774, 'status' => 'occupied', 'callsign' => 'QFA456', 'arrival' => null],
        ['bay' => 'D59', 'navigraph' => '59', 'lat' => -33.9360, 'lon' => 151.1769, 'status' => 'available', 'callsign' => null, 'arrival' => null],
    ]]];

    $airport = [
        'icao' => 'YSSY', 'name' => 'Sydney', 'status' => 'active', 'lat' => -33.9461, 'lon' => 151.1772,
        'stands' => [[
            'bay' => 'D57A', 'navigraph' => '57A', 'name' => 'Domestic 57A (D57A)', 'terminal' => 'T2',
            'lat' => -33.9351, 'lon' => 151.1763, 'max_size' => 'B738', 'aircraft' => ['A320', 'B738'],
            'operators' => ['VOZ'], 'pax_type' => 'DOM',
        ]],
    ];

    $option = [
        'bay' => 'D57A', 'navigraph' => '57A', 'name' => 'Domestic 57A (D57A)', 'terminal' => 'T2', 'max_size' => 'B738',
        'operators' => ['VOZ'], 'pax_type' => 'DOM', 'lat' => -33.9351, 'lon' => 151.1763,
        'recommended' => true, 'group' => 'own', 'status' => 'available', 'status_label' => 'Available',
    ];

    $state = [
        'available' => true,
        'flight' => [
            'callsign' => 'VOZ123', 'cid' => 1234567, 'departure' => 'YMML', 'arrival' => 'YSSY', 'aircraft' => 'B738',
            'status' => 'Inbound', 'airport_name' => 'Sydney',
        ],
        'max' => 3,
        'locked' => false,
        'lock_reason' => null,
        'assigned_bay' => null,
        'requests' => [['position' => 1] + $option],
        'last_change' => ['source' => 'radar', 'source_label' => 'VATSIM Radar', 'at' => '2026-11-26T08:59:12+00:00'],
        'options' => [$option],
    ];

    $put = ['callsign' => 'VOZ123', 'bays' => [['navigraph' => '57A', 'lat' => -33.9351, 'lon' => 151.1763], '58']];
@endphp

<div class="oz-api">
    <h1>OzBays API - VATSIM Radar</h1>
    <p>
        Live OzBays data for showing bay status on a map, plus a token-protected API for picking a pilot's requested bays.
        All responses are JSON. Base URL: <code>{{ $base }}</code>
    </p>
    <p>
        Stands are matched to Navigraph using each bay's <code>navigraph</code> field - the stand's Navigraph (AMDB) <code>name</code>.
        A bay without one has <code>navigraph: null</code>.
    </p>
    <p>
        <strong>Names can repeat at one airport</strong> - Sydney has an international and a domestic "1". Match on <code>navigraph</code> and
        take the closest by <code>lat</code>/<code>lon</code>. These are OzBays positions, so expect them to be some metres off.
    </p>
    <p>
        <strong>Several bays can be on one stand</strong> - e.g. OzBays I6, I6A and I6B are all Navigraph stand 6, so each has <code>navigraph: "6"</code>.
        When showing one status for a stand, use the busiest of its bays: occupied, then reserved, then available.
    </p>

    <h4>Public endpoints</h4>
    <p>No token needed. Limited to 120 requests a minute per IP. Data refreshes about once a minute.</p>

    <h5><span class="oz-method oz-get">GET</span><code>/flights</code></h5>
    <p>Every flight OzBays is tracking, keyed by callsign.</p>
    <x-json :data="$flights" />
    <p><code>assigned_bay</code> is <code>null</code> until OzBays assigns a bay.</p>

    <h5><span class="oz-method oz-get">GET</span><code>/bays</code> &nbsp;or&nbsp; <code>/bays/{icao}</code></h5>
    <p>Live status of every bay, keyed by airport. <code>status</code> is <code>available</code>, <code>reserved</code> (an arrival has been assigned it) or <code>occupied</code>.</p>
    <x-json :data="$bays" />

    <h5><span class="oz-method oz-get">GET</span><code>/airports</code></h5>
    <p>Airports OzBays covers: <code>icao</code>, <code>name</code>, <code>status</code> (<code>active</code> or <code>testing</code>), <code>lat</code>, <code>lon</code>.</p>

    <h5><span class="oz-method oz-get">GET</span><code>/airports/{icao}</code></h5>
    <p>An airport's stands, with coordinates.</p>
    <x-json :data="$airport" />

    <h4>Pilot bay requests</h4>
    <p>
        A pilot can ask for up to 3 bays, in order. When OzBays assigns their bay it tries the first choice first, then the second and third,
        and falls back to normal allocation if none are free. The list is shared with the pilot's OzBays dashboard - either side can change it,
        and <code>last_change</code> shows where it was last set.
    </p>
    <p>
        Every request needs <code>Authorization: Bearer &lt;token&gt;</code>. Limit: 600 requests a minute. The pilot must have a flight
        OzBays is tracking: <code>cid</code> is their VATSIM CID, and <code>callsign</code> (where given) must match that flight.
        Only let a signed-in pilot change their own CID.
    </p>

    <h5><span class="oz-method oz-get">GET</span><code>/pilots/{cid}/bay-requests?callsign=VOZ123</code></h5>
    <x-json :data="$state" />
    <table class="table">
        <tr><th>available</th><td><code>false</code> when the flight isn't arriving at an OzBays airport - only <code>flight</code> and <code>max</code> are returned with it.</td></tr>
        <tr><th>locked</th><td><code>true</code> once a bay is assigned or the aircraft is on the ground. Requests can't change after that; <code>assigned_bay</code> shows the result and <code>requested_position</code> which choice it was (or <code>null</code>).</td></tr>
        <tr><th>requests</th><td>The current choices, first choice first. A choice made on the dashboard may be a stand without a Navigraph name (<code>navigraph: null</code>) - show it, but it can't be sent back until it has one.</td></tr>
        <tr><th>options</th><td>Every stand the aircraft fits that has a Navigraph name, best match first. <code>recommended: true</code> stands are the ones normal allocation would use (the airline's own, open and shared bays of the right type); show the rest behind a "show all" option. <code>group</code> is <code>own</code>, <code>open</code>, <code>shared</code> or <code>other</code>.</td></tr>
        <tr><th>status</th><td><code>available</code>, <code>reserved</code>, <code>occupied</code>, or <code>assigned</code> (assigned to this pilot).</td></tr>
    </table>

    <h5><span class="oz-method oz-put">PUT</span><code>/pilots/{cid}/bay-requests</code></h5>
    <p>Replaces the pilot's choices. Bays are named by their <strong>Navigraph name</strong>, first choice first. Send the stand's <code>lat</code> and <code>lon</code> with it (recommended) so the right one is picked where names repeat: the closest OzBays stand with that name within 200 m is used. A plain name works when only one stand has it. If several bays are on the stand, OzBays takes the best free one the aircraft fits; to choose a particular bay, send the <code>lat</code>/<code>lon</code> that <code>options</code> gives for it. Send an empty list to clear them.</p>
    <x-json :data="$put" />
    <p>Returns the same body as GET.</p>

    <h5><span class="oz-method oz-delete">DELETE</span><code>/pilots/{cid}/bay-requests?callsign=VOZ123</code></h5>
    <p>Clears the pilot's choices. Returns the same body as GET.</p>

    <h5>Errors</h5>
    <p>Errors have an <code>error</code> code and a readable <code>message</code>. Errors about a known flight also include the current state, so you can redraw from it.</p>
    <table class="table">
        <tr><th>401</th><td><code>unauthorized</code></td><td>Missing or wrong token.</td></tr>
        <tr><th>404</th><td><code>not_tracked</code></td><td>OzBays isn't tracking a flight for that CID.</td></tr>
        <tr><th>409</th><td><code>callsign_mismatch</code></td><td>The CID is flying under a different callsign.</td></tr>
        <tr><th>422</th><td><code>unknown_bay</code></td><td>No stand at the arrival airport has that Navigraph name - see <code>unknown_bays</code>. Also returned when a position was sent and no bay with that name is within 200 m.</td></tr>
        <tr><th>422</th><td><code>ambiguous_bay</code></td><td>More than one stand has that name and no position was sent - see <code>ambiguous_bays</code>.</td></tr>
        <tr><th>422</th><td><code>invalid</code></td><td>The same bay was sent twice.</td></tr>
        <tr><th>422</th><td><code>not_allowed</code></td><td>The aircraft doesn't fit one of the stands.</td></tr>
        <tr><th>422</th><td><code>locked</code></td><td>A bay is already assigned, or the aircraft has landed.</td></tr>
        <tr><th>422</th><td><code>not_ozbays_airport</code></td><td>The flight isn't arriving at an OzBays airport.</td></tr>
        <tr><th>422</th><td><em>(validation)</em></td><td>Bad body - more than 3 bays, a malformed bay, missing callsign. Laravel's <code>errors</code> object lists each problem.</td></tr>
        <tr><th>429</th><td></td><td>Rate limit reached.</td></tr>
    </table>
</div>

@endsection
