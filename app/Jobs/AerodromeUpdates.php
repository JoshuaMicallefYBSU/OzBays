<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use App\Models\Airports;
use App\Services\AirportImporter;
use App\Services\ErrorReporter;

class AerodromeUpdates implements ShouldQueue
{
    use Queueable;

    /** @param array<int, string>|null $divisions only airports in these, or null for every airport */
    public function __construct(private ?array $divisions = null)
    {
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $importer = app(AirportImporter::class);

        ### UPDATE THE AIRPORTS & BAYS
        // Grab every Airport JSON File uploaded to the site (one file per airport).
        // Airports without a file are left as they are in the database.
        $files = File::glob(AirportImporter::directory().'/*.json');

        foreach($files as $file){
            $airport = json_decode(File::get($file), true);

            if ($this->divisions !== null && ! $this->isIncluded($airport)) {
                continue;
            }

            $errors = $importer->validate($airport);

            // Don't touch the airport if its file is broken - keep whatever is already in the database
            if (!empty($errors)) {
                Log::error('AerodromeUpdates: skipped invalid file '.basename($file), $errors);
                app(ErrorReporter::class)->send('[OzBays] Airport File Skipped', basename($file)." is invalid, so the airport was left as it was:\n".implode("\n", $errors));
                continue;
            }

            $importer->import($airport);
        }
    }

    // Both the division it is in now and the one its file would put it in
    private function isIncluded($airport): bool
    {
        $current = Airports::where('icao', $airport['icao'] ?? null)->value('division');
        $divisions = array_filter([$current, $airport['division'] ?? null]);

        return $divisions !== [] && array_diff($divisions, $this->divisions) === [];
    }
}
