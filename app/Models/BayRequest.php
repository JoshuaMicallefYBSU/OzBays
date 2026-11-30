<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BayRequest extends Model
{
    // Most bays a pilot can request for one flight
    public const MAX_REQUESTS = 3;

    // Where a pilot can set their requests, and how each is named to them
    public const SOURCE_DASHBOARD = 'dashboard';
    public const SOURCE_RADAR = 'radar';

    public const SOURCES = [
        self::SOURCE_DASHBOARD => 'OzBays',
        self::SOURCE_RADAR => 'VATSIM Radar',
    ];

    protected $fillable = [
        'user_id',
        'callsign',
        'airport',
        'bay_id',
        'position',
        'source', // where the choices were last set - see SOURCES
    ];

    protected $casts = [
        'position' => 'integer',
    ];

    public function bay()
    {
        return $this->belongsTo(Bays::class, 'bay_id', 'id');
    }

    // The requests that belong to this flight - same pilot, callsign and arrival airport - first choice first
    public function scopeForFlight($query, Flights $flight)
    {
        return $query->where('user_id', (int) $flight->cid)
            ->where('callsign', $flight->callsign)
            ->where('airport', $flight->arr)
            ->orderBy('position');
    }
}
