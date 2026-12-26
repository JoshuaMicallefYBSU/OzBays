<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One arrival AeroDataBox listed, with AirLabs' gate for it at the same moment (App\Jobs\AeroDataBoxTrialJob).
 */
class AeroDataBoxTrialFlight extends Model
{
    use MassPrunable;

    public const SAME = 'same';
    public const DIFFERENT = 'different';
    public const ONLY_AERODATABOX = 'only_aerodatabox';
    public const ONLY_AIRLABS = 'only_airlabs';
    public const NEITHER = 'neither';

    // 'result' is null when there was no AirLabs data to compare with
    public const RESULTS = [
        self::SAME => 'Same gate',
        self::DIFFERENT => 'Different gate',
        self::ONLY_AERODATABOX => 'Only AeroDataBox',
        self::ONLY_AIRLABS => 'Only AirLabs',
        self::NEITHER => 'Neither',
    ];

    public const KEEP_DAYS = 30;

    protected $table = 'aerodatabox_trial_flights';

    protected $guarded = ['id'];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'callsign_guessed' => 'boolean',
    ];

    // Deleted by the daily model:prune in routes/console.php
    public function prunable(): Builder
    {
        return static::where('scheduled_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
