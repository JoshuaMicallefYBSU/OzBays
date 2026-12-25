@extends('layouts.app')

@section('content')
    <h1>Airport Admin View</h1>
    <p>View the airports in your divisions. <i>Data is updated hourly from the airport JSON files uploaded to the OzBays Servers.</i></p>

    @can('import airports')
        <div class="pb-3">
            <a href="{{route('dashboard.admin.airport.import')}}" class="btn oz-btn oz-btn-primary"><i class="fas fa-upload"></i> Import Airport</a>
        </div>
    @endcan

    <table id="dataTable" class="table table-hover" style="text-align: center; font-size: 12px;">
            <thead>
                <tr>
                    <th scope="col">Airport Name</th>
                    <th scope="col">Division</th>
                    <th scope="col"># of Bays</th>
                    <th scope="col">Status</th>
                    <th scope="col">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach($airports as $airport)
                    <tr>  
                        <td>{{$airport->name}} Airport ({{$airport->icao}})</td>
                        <td>{{$airport->division}}</td>
                        <td>{{$airport->all_bays_count}}</td>
                        <td>
                            <b>
                                @if($airport->status == "disabled") <x style="color: red">Disabled</x> @endif
                                @if($airport->status == "testing") <x style="color: rgb(255, 179, 0)">In Testing</x> @endif
                                @if($airport->status == "active") <x style="color: green">Active</x> @endif
                            </b>
                        </td>
                        <td><a href="{{route('dashboard.admin.airport.view', [$airport->icao])}}">View Info</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
@endsection