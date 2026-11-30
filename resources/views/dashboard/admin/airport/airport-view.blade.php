@extends('layouts.app')

@section('content')

    @include('partials.message', [
        'type' => 'info',
        'message' => "NOTE: Information on this page is not yet editable. This is for viewing purposes only."
    ])

    @can('import airports')
        @if(session('airport_file_updated') && $hasSiteFile)
            <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap">
                <span><i class="fa-solid fa-file-code"></i> {{$airport->icao}}.json has been rebuilt with these changes. Download it to update the copy on GitHub.</span>
                <a href="{{route('dashboard.admin.airport.download', $airport->icao)}}" class="btn btn-sm btn-primary mt-1 mt-md-0"><i class="fa-solid fa-download"></i> Download {{$airport->icao}}.json</a>
            </div>
        @endif
    @endcan

    <div class="row">
        <div class="col-md-7">
            <h1>Airport Info - {{$airport->name}} ({{$airport->icao}})</h1>
            <p>Airport & Bay Information for {{$airport->name}} Airport</p>

            <div class="pb-3">
                <a href="{{route('dashboard.admin.airport.all')}}"> <i class="fas fa-arrow-left"></i> See All Airports</a>
                @can('import airports')
                    <a href="{{route('dashboard.admin.airport.navigraph', $airport->icao)}}" class="ml-3"><i class="fa-solid fa-map-pin"></i> Navigraph Names</a>
                    @if($hasSiteFile)
                        <a href="{{route('dashboard.admin.airport.download', $airport->icao)}}" class="ml-3"><i class="fa-solid fa-download"></i> Download {{$airport->icao}}.json</a>
                    @endif
                @endcan
            </div>
        </div>
    </div>


    {{-- Airport Information --}}
    <div class="row">
        <div class="col-md-8">

            {{-- AIrport Information Row --}}
            <h3>Airport Info</h3>
            <div class="row">
                {{-- Left Collum --}}
                <div class="col-md-4">
                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">Name</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->name}} Airport">
                    </div>

                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">Status</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->status}}">
                    </div>

                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">Live Bay</span>
                        </div>
                        @if($airport->live_bays == 0)<input type="text" class="form-control" value="Inactive">@endif
                        @if($airport->live_bays == 1)<input type="text" class="form-control" value="Active">@endif
                    </div>
                </div>

                {{-- Middle Collum --}}
                <div class="col-md-4">
                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">lat</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->lat}}">
                    </div>

                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">lon</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->lon}}">
                    </div>
                </div>

                {{-- Right Collum --}}
                <div class="col-md-4">
                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">elt</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->eibt_variable}}">
                    </div>

                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">taxi</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->taxi_time}}">
                    </div>

                    <div class="input-group mb-3">
                        <div class="input-group-prepend">
                            <span class="input-group-text" id="basic-addon1">Live Times</span>
                        </div>
                        <input type="text" class="form-control" value="{{$airport->live_update_times}}">
                    </div>
                </div>
            </div>

            <h3 class="mt-2">Airport Bays</h3>
                <table id="dataTable" class="table table-hover" style="text-align: center">
                    <thead>
                        <tr>
                            <th scope="col">Identifier</th>
                            <th scope="col">Max Aircraft</th>
                            <th scope="col">Operator</th>
                            <th scope="col">Bay Type</th>
                            <th scope="col">IRL Gate</th>
                            <th scope="col">Navigraph</th>
                            <th scope="col">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($airport->allBays as $bay)
                            <tr>
                                <td>{{$bay->bay}}</td>
                                <td>{{$bay->aircraft}}</td>
                                <td>{{$bay->operators ?? 'all operators'}}</td>
                                <td>{{$bay->pax_type ?? 'all types'}}</td>
                                <td>{{$bay->gate ?? '—'}}</td>
                                <td>{{$bay->navigraph ?? '—'}}</td>
                                <td><a href="{{route('dashboard.admin.bay.view', [$airport->icao, $bay->bay])}}">View Info</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
        </div>

        {{-- Map Section --}}
        <div class="col-md-4">
            <div class="row" style="margin-bottom: 10px;">

                {{-- Airport Status --}}
                @if($airport->status == 'testing')
                    @can('update status')
                        <a data-target="#activateAirportModal" data-toggle="modal" style="cursor: pointer" class="btn btn-success">Activate Airport</a><br>
                    @endcan
                @endif

                @if($airport->status == 'active')
                    @can('update status')
                        <a data-target="#disableAirportModal" data-toggle="modal" style="cursor: pointer" class="btn btn-danger">Disable Airport</a><br>
                    @endcan
                @endif

                {{-- Live Bays Status --}}
                @if($airport->live_bays == 0)
                    @can('update status')
                        <a data-target="#activateLiveModal" data-toggle="modal" style="cursor: pointer; margin-left: 10px;" class="btn btn-success">Activate Live Bays</a><br>
                    @endcan
                @endif

                @if($airport->live_bays == 1)
                    @can('update status')
                        <a data-target="#deactivateLiveModal" data-toggle="modal" style="cursor: pointer; margin-left: 10px;" class="btn btn-danger">Deactivate Live Bays</a><br>
                    @endcan
                @endif
                
            </div>

            <iframe
                src="{{ route('mapEmbed', ['lat' => $airport->lat, 'lon' => $airport->lon, 'zoom' => '12.5', 'hide_info' => true]) }}"
                style="width:100%; height:500px; border:none;"
            ></iframe>

            {{-- Delete Airport --}}
            @can('delete airports')
                <div class="oz-danger-zone mt-4">
                    <h5><i class="fa fa-exclamation-triangle"></i> Delete Airport</h5>
                    <p>Permanently removes {{$airport->icao}}, all {{$airport->allBays->count()}} of its bays, any bay assignments and its uploaded airport file. Flight history is kept.</p>
                    <a data-target="#deleteAirportModal" data-toggle="modal" style="cursor: pointer" class="btn btn-danger">Delete {{$airport->icao}}</a>
                </div>
            @endcan
        </div>

    </div>

    {{-- Delete Airport Modal --}}
    @can('delete airports')
    <div class="modal fade" id="deleteAirportModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">Delete {{$airport->name}} ({{$airport->icao}})?</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                <form action="{{route('dashboard.admin.airport.delete', $airport->icao)}}" method="POST">
                    @csrf
                    @method('DELETE')
                    <div class="modal-body">
                        <p>This <b>can't be undone</b>. It deletes the airport, all of its bays, any current bay assignments and its uploaded airport file. To bring it back, the airport file has to be imported again.</p>

                        <label for="confirm_icao">Type <b>{{$airport->icao}}</b> to confirm</label>
                        <input required type="text" name="confirm_icao" id="confirm_icao" class="form-control" autocomplete="off" pattern="{{$airport->icao}}" placeholder="{{$airport->icao}}">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button>
                        <input type="submit" class="btn btn-danger" value="Delete {{$airport->icao}}">
                    </div>
                </form>

            </div>
        </div>
    </div>
    @endcan

    {{-- Disable Airport Modal --}}
    <div class="modal fade" id="disableAirportModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLongTitle">Are you sure?</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                
                <form action="{{route('dashboard.admin.airport.disable')}}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <p>This will mark the airport as 'In Testing', which will stop it from active interaction with <u>OzStrips</u> and <u>Hoppie</u> Servers.<br><br><b>This Function should only be used when OzBays is having a meltdown or a moment, and needs to be taken offline for investigation.</b></p>

                        <input required type="hidden" value={{$airport->icao}} name="icao" maxlength="9" id="" class="form-control">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-dismiss="modal">Close</button>
                        <input type="submit" class="btn btn-danger" value="Deactivate {{$airport->icao}}">
                    </div>
                </form>

            </div>
        </div>
    </div>

    {{-- Activate Airport Modal --}}
    <div class="modal fade" id="activateAirportModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLongTitle">Are you sure?</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                
                <form action="{{route('dashboard.admin.airport.activate')}}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <p>This will mark the airport as 'Active', which will <b>enable</b> interaction with <u>OzStrips</u> and <u>Hoppie</u> Servers for <b>ALL PILOTS</b>.<br><br>This should only be used after whatever placed the Airport in Testing has been fixed.</p>

                        <input required type="hidden" value={{$airport->icao}} name="icao" maxlength="9" id="" class="form-control">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-dismiss="modal">Close</button>
                        <input type="submit" class="btn btn-success" value="Activate {{$airport->icao}}">
                    </div>
                </form>

            </div>
        </div>
    </div>

    {{-- Activate Live Bays Modal --}}
    <div class="modal fade" id="activateLiveModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLongTitle">Are you sure?</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                
                <form action="{{route('dashboard.admin.airport.live-activate')}}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <p>This will mark the Live Bay status as 'Active', which will <b>enable</b> pulling IRL Flight Data via the AirLabs API.</p>

                        <input required type="hidden" value={{$airport->icao}} name="icao" maxlength="9" id="" class="form-control">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-dismiss="modal">Close</button>
                        <input type="submit" class="btn btn-success" value="Activate {{$airport->icao}} Live Bays">
                    </div>
                </form>

            </div>
        </div>
    </div>

    {{-- Disable Live Bays Modal --}}
    <div class="modal fade" id="deactivateLiveModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exampleModalLongTitle">Are you sure?</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                
                <form action="{{route('dashboard.admin.airport.live-disable')}}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <p>This will deactivate the live bay functionality for {{$airport->icao}}.</p>

                        <input required type="hidden" value={{$airport->icao}} name="icao" maxlength="9" id="" class="form-control">
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" data-dismiss="modal">Close</button>
                        <input type="submit" class="btn btn-danger" value="Deactivate {{$airport->icao}} Live Bays">
                    </div>
                </form>

            </div>
        </div>
    </div>
    
@endsection