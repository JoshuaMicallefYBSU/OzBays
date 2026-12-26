<?php

namespace App\Jobs\Concerns;

use App\Models\Bays;
use Illuminate\Support\Collection;

/**
 * Matches an IRL gate to OzBays bays - the same way for AirLabs (LiveBaysJob) and AeroDataBox (AeroDataBoxTrialJob).
 */
trait MatchesGates
{
    /** @var array<string, Collection> */
    private array $bays = [];

    // An airport's bays - loaded once per run, as every flight is matched against them
    private function airportBays(string $icao): Collection
    {
        return $this->bays[$icao] ??= Bays::where('airport', $icao)->get();
    }

    // Gate listed on one or more stands' "Gate" in the airport file
    private function isGateGroup(array $flight): bool
    {
        return Bays::behindGate($this->airportBays($flight['arrival']), $flight['gate'], $flight['terminal'] ?? null)->isNotEmpty();
    }

    // Match an IRL gate to an OzBays bay. Exact match first, then a bay with the same number and any
    // letter prefix (gate "4" -> "C4", "A57" -> "D57", but never "B24"). If that finds more than one
    // bay the gate is ambiguous, so return null and let it be recorded as a missing bay.
    private function findBay(array $flight): ?Bays
    {
        $gate = strtoupper(trim((string) $flight['gate']));

        $bays = $this->airportBays($flight['arrival'])
            ->when($flight['terminal'], fn ($all, $terminal) => $all->filter(fn ($bay) => stripos((string) $bay->terminal, $terminal) !== false));

        $exact = $bays->first(fn ($bay) => strtoupper($bay->bay) === $gate);
        if ($exact !== null) {
            return $exact;
        }

        // A gate group wins over the loose number match below - otherwise YBSU gate "2" would become bay GA2
        if ($this->isGateGroup($flight)) {
            return null;
        }

        // Split the gate into letter prefix, number and sub-stand letter. The prefix is ignored because
        // AirLabs' letters don't always match ours (JST417 at YSSY comes through as "A57", the stand is D57).
        if (! preg_match('/^[A-Z]*(\d+)([A-Z]?)$/', $gate, $m)) {
            return null;
        }
        [, $number, $suffix] = $m;

        $find = fn (string $pattern) => $bays->filter(fn ($bay) => preg_match($pattern, strtoupper($bay->bay)));

        // Same number and sub-stand letter first, so gate "57" is D57 and not ambiguous with D57A/D57B
        $matches = $find('/^[A-Z]*' . $number . $suffix . '$/');

        // Nothing? Allow a sub-stand letter (gate "4" -> "4A")
        if ($matches->isEmpty()) {
            $matches = $find('/^[A-Z]*' . $number . '[A-Z]?$/');
        }

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
