<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Flights extends Model
{
    protected $fillable = [
        'callsign',
        'cid',
        'dep',
        'arr',
        'ac',
        'hdg',
        'type',
        'lat',
        'lon',
        'speed',
        'alt',
        'distance',
        'route_distance',
        'elt',
        'eibt',
        'status',
        'online',
        'current_bay',
        'scheduled_bay',
        'filed_etd',
        'landed_at',
        'departed_at',
        'arrived_at',
        'flight_recorded',
    ];

    protected $casts = [
        'elt' => 'datetime',
        'eibt' => 'datetime',
        'filed_etd' => 'datetime',
        'landed_at' => 'datetime',
        'departed_at' => 'datetime',
        'arrived_at' => 'datetime',
    ];

    public function assignedBay()
    {
        return $this->hasMany(BayAllocations::class, 'callsign', 'id');
    }

    public function mapBay()
    {
        return $this->hasOne(Bays::class, 'id', 'scheduled_bay');
    }

    public function bayConflict()
    {
        return $this->hasOne(BayConflicts::class, 'id', 'callsign');
    }

    public function arrivalAirport()
    {
        return $this->hasOne(Airports::class, 'icao', 'arr');
    }

    public function liveBay()
    {
        return $this->hasOne(FlightLiveBays::class, 'callsign', 'callsign')->withDefault();
    }
}
