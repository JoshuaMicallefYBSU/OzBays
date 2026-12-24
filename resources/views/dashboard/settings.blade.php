@extends('layouts.app')

@section('content')
    <h1>OzBays Settings</h1>
    <p>Settings that only affect OzBays.</p>

    <div class="pb-3">
        <a href="{{route('dashboard.index')}}"> <i class="fas fa-arrow-left"></i> Back to Dashboard</a>
    </div>

    <form action="{{route('dashboard.settings.update')}}" method="POST">
        @csrf
        @method('PUT')

        <div class="custom-control custom-switch mb-1">
            <input type="hidden" name="hoppie_usage" value="0">
            <input type="checkbox" class="custom-control-input" id="hoppie_usage" name="hoppie_usage" value="1" aria-describedby="hoppie-help" @checked((bool) old('hoppie_usage', $hoppie))>
            <label class="custom-control-label" for="hoppie_usage"><strong>Send me messages over the Hoppie network</strong></label>
        </div>
        <p id="hoppie-help" class="text-muted">OzBays sends your bay while you are connected to VATSIM. Your aircraft must be connected to Hoppie too.</p>
        @error('hoppie_usage') <p class="text-danger">{{$message}}</p> @enderror

        <button type="submit" class="btn oz-btn oz-btn-primary">Save Settings</button>
    </form>

    <hr>
    <p>Your name, emails, Discord and announcements are shared by all of the Oz projects. <a href="{{config('ozsystems.url')}}/profile">Change them on your OzSystems profile</a>.</p>
@endsection
