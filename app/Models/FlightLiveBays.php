<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class FlightLiveBays extends Model
{
    protected $table = 'flight_live_bay';

    protected $fillable = [
        'id',
        'callsign',
        'airport',
        'departure',
        'terminal',
        'gate',
        'match',
        'scheduled_bay',
    ];

    // 'bay' = the IRL gate is one OzBays bay (scheduled_bay), 'gate' = it's a gate covering several stands
    public const MATCH_BAY = 'bay';
    public const MATCH_GATE = 'gate';

    public function bayInfo()
    {
        return $this->hasOne(Bays::class, 'id', 'scheduled_bay');
    }

    public function isGateMatch(): bool
    {
        return $this->match === self::MATCH_GATE;
    }

    // Stands behind the IRL gate (gate matches only). Pass the airport's bays when they are already loaded.
    public function gateBays(?Collection $airportBays = null)
    {
        if (! $this->isGateMatch()) {
            return collect();
        }

        return $airportBays === null
            ? Bays::atGate($this->airport, $this->gate, $this->terminal)
            : Bays::behindGate($airportBays, $this->gate, $this->terminal);
    }

    // Rows that point at something - a single bay, or a gate group
    public function scopeMatched($query)
    {
        return $query->where(fn ($q) => $q->whereNotNull('scheduled_bay')->orWhere('match', self::MATCH_GATE));
    }
}
