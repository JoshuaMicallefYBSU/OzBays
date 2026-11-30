<?php

namespace App\Services;

/**
 * Lines OzBays bays up with Navigraph stand names (the "Navigraph" key in an airport file), so VATSIM Radar can
 * show OzBays bay status on its Navigraph stands and send bay requests by Navigraph name.
 *
 * The gate list is the JSON from VATSIM Radar's Navigraph airport endpoint, pasted in by an admin (it needs a
 * Navigraph subscription, so the server doesn't fetch it). Its exact shape isn't fixed here - any list of objects
 * with a "name" is read, with coordinates taken from lat/lon style keys or GeoJSON when present.
 */
class NavigraphMatcher
{
    // A gate this close (metres) to a bay with no name match is offered as the match
    public const NEAREST_METRES = 30;

    // "D1" is matched to the stand called "1" when it is within this distance
    public const NUMBER_METRES = 150;

    // Names aren't unique at an airport (e.g. Sydney has an international and a domestic "1"), and several bays can be
    // on one stand. Bays with the same name this close together are on the same stand.
    public const SAME_NAME_METRES = 100;

    // Entries with the same name closer than this are the same stand listed twice
    private const SAME_STAND_METRES = 15;

    /**
     * Read the gates out of a pasted JSON document: [['name' => 'D57A', 'lat' => ?float, 'lon' => ?float], ...]
     * Returns null when the text isn't JSON or no gate list can be found in it.
     */
    public function parseGates(string $json): ?array
    {
        $data = json_decode(trim($json), true);

        if (! is_array($data)) {
            return null;
        }

        $lists = [];
        $this->findLists($data, '', $lists);

        if ($lists === []) {
            return null;
        }

        // Prefer a list under a gate/stand/parking key, otherwise the longest one
        usort($lists, function ($a, $b) {
            $aKey = (int) preg_match('/gate|stand|parking/i', $a['key']);
            $bKey = (int) preg_match('/gate|stand|parking/i', $b['key']);

            return [$bKey, count($b['items'])] <=> [$aKey, count($a['items'])];
        });

        $gates = [];
        $byName = [];
        foreach ($lists[0]['items'] as $item) {
            $name = trim((string) $item['name']);
            if ($name === '') {
                continue;
            }

            [$lat, $lon] = $this->coordinates($item);
            $gate = ['name' => $name, 'lat' => $lat, 'lon' => $lon];

            foreach ($byName[strtoupper($name)] ?? [] as $other) {
                $metres = $this->distance($gate, $other);
                if ($metres === null || $metres < self::SAME_STAND_METRES) {
                    continue 2;
                }
            }

            $byName[strtoupper($name)][] = $gate;
            $gates[] = $gate;
        }

        return $gates === [] ? null : $gates;
    }

    /**
     * Suggest a Navigraph name for every bay.
     *
     * @param  array  $bays  [bayCode => ['lat' => , 'lon' => , 'current' => ?string]]
     * @param  array  $gates  from parseGates
     * @param  array|null  $arinc  optional second list (ARINC) - only used to flag names it doesn't have
     * @return array [bayCode => ['name' => ?string, 'gate' => ?int (index in $gates), 'method' => current|exact|normalised|number|nearest|none, 'distance' => ?int,
     *               'in_list' => bool, 'in_arinc' => ?bool, 'duplicate' => bool]]
     */
    public function match(array $bays, array $gates, ?array $arinc = null): array
    {
        $byName = [];
        $byNormalised = [];
        foreach ($gates as $index => $gate) {
            $byName[strtoupper($gate['name'])][] = $index;
            $byNormalised[self::normalise($gate['name'])][] = $index;
        }

        $arincNames = $arinc === null ? null : array_flip(array_map(fn ($gate) => strtoupper($gate['name']), $arinc));

        $rows = [];
        foreach ($bays as $bayCode => $bay) {
            $bayCode = (string) $bayCode;
            $current = trim((string) ($bay['current'] ?? ''));
            $index = null;
            $method = 'none';

            if (($index = $this->closest($bay, $byName[strtoupper($current)] ?? [], $gates)) !== null) {
                $method = 'current';
            } elseif (($index = $this->closest($bay, $byName[strtoupper($bayCode)] ?? [], $gates)) !== null) {
                $method = 'exact';
            } elseif (($index = $this->closest($bay, $byNormalised[self::normalise($bayCode)] ?? [], $gates)) !== null) {
                $method = 'normalised';
            } elseif (preg_match('/^[A-Z]+(\d.*)$/i', $bayCode, $m)
                && ($index = $this->closest($bay, $byNormalised[self::normalise($m[1])] ?? [], $gates, self::NUMBER_METRES)) !== null) {
                $method = 'number';
            } elseif (($index = $this->closest($bay, array_keys($gates), $gates, self::NEAREST_METRES)) !== null) {
                $method = 'nearest';
            } elseif ($current !== '') {
                $method = 'current'; // keep a name already in the file even though this list doesn't have it
            }

            $name = $index !== null ? $gates[$index]['name'] : ($method === 'current' ? $current : null);
            $distance = in_array($method, ['number', 'nearest'], true) ? $this->distance($bay, $gates[$index]) : null;

            $rows[$bayCode] = [
                'name' => $name,
                'gate' => $index,
                'method' => $method,
                'distance' => $distance === null ? null : (int) round($distance),
                'in_list' => $index !== null,
                'in_arinc' => $name === null || $arincNames === null ? null : isset($arincNames[strtoupper($name)]),
                'duplicate' => false,
            ];
        }

        // The same stand suggested for more than one bay
        $key = fn ($row) => $row['gate'] !== null ? 'gate '.$row['gate'] : 'name '.strtoupper((string) $row['name']);
        $counts = array_count_values(array_map($key, $rows));
        foreach ($rows as &$row) {
            $row['duplicate'] = $row['name'] !== null && $counts[$key($row)] > 1;
        }

        return $rows;
    }

    /**
     * Navigraph stands no OzBays bay was matched to - candidates for new bays.
     * [['name', 'lat', 'lon', 'gate' => index, 'bay' => suggested bay code, 'clash' => bool (that code is already taken)]]
     */
    public function unmatchedGates(array $rows, array $gates, array $existingBayCodes): array
    {
        $used = array_flip(array_filter(array_column($rows, 'gate'), fn ($index) => $index !== null));
        $taken = array_flip(array_map(fn ($code) => strtoupper((string) $code), $existingBayCodes));

        $missing = [];
        foreach ($gates as $index => $gate) {
            if (! isset($used[$index])) {
                $missing[] = $gate + ['gate' => $index, 'bay' => strtoupper(preg_replace('/\s+/', '', $gate['name']))];
            }
        }

        usort($missing, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

        foreach ($missing as &$gate) {
            $gate['clash'] = isset($taken[$gate['bay']]);
            $taken[$gate['bay']] = true; // two new stands with the same name can't both use it as their code
        }

        return $missing;
    }

    // "Bay 05A", "STAND 5A" and "5a" all become "5A"
    public static function normalise(string $name): string
    {
        $name = strtoupper($name);
        $name = preg_replace('/^(BAY|STAND|GATE|PARKING|PARK|STD)\s*/', '', $name);
        $name = preg_replace('/[^A-Z0-9]/', '', $name);

        return preg_replace('/(?<![0-9])0+(?=[0-9])/', '', $name);
    }

    // Which of these gates (indexes) is closest to the bay. Without positions the first one is used, unless a limit was given.
    private function closest(array $bay, array $indexes, array $gates, ?int $limit = null): ?int
    {
        $best = null;
        $bestMetres = null;
        foreach ($indexes as $index) {
            $metres = $this->distance($bay, $gates[$index]);
            if ($metres === null || ($limit !== null && $metres > $limit)) {
                continue;
            }
            if ($bestMetres === null || $metres < $bestMetres) {
                [$best, $bestMetres] = [$index, $metres];
            }
        }

        return $best ?? ($limit === null ? ($indexes[0] ?? null) : null);
    }

    // Metres between two things with a lat/lon, or null when either has no position
    private function distance(array $a, array $b): ?float
    {
        foreach ([$a, $b] as $point) {
            if (! is_numeric($point['lat'] ?? null) || ! is_numeric($point['lon'] ?? null)) {
                return null;
            }
        }

        return self::metres((float) $a['lat'], (float) $a['lon'], (float) $b['lat'], (float) $b['lon']);
    }

    /**
     * What tells apart stands that share a name, for the dropdown - "near I1 (FRT)". Null for names used once.
     *
     * @param  array  $bays  [bayCode => ['lat', 'lon', 'type']]
     */
    public function gateLabels(array $gates, array $bays): array
    {
        $counts = array_count_values(array_map(fn ($gate) => strtoupper($gate['name']), $gates));

        return array_map(function ($gate) use ($counts, $bays) {
            if ($counts[strtoupper($gate['name'])] < 2) {
                return null;
            }

            $near = null;
            $nearMetres = null;
            foreach ($bays as $bayCode => $bay) {
                $metres = $this->distance($gate, $bay);
                if ($metres !== null && ($nearMetres === null || $metres < $nearMetres)) {
                    [$near, $nearMetres] = [$bayCode, $metres];
                }
            }

            return $near === null ? null : 'near '.$near.(! empty($bays[$near]['type']) ? ' ('.$bays[$near]['type'].')' : '');
        }, $gates);
    }

    public static function metres(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2 + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lon2 - $lon1) * $rad / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    // Every list of objects (with a string "name") anywhere in the document - GeoJSON features are flattened
    private function findLists(array $node, string $key, array &$lists): void
    {
        if (array_is_list($node) && $node !== []) {
            $items = [];
            foreach ($node as $item) {
                if (is_array($item) && isset($item['properties']) && is_array($item['properties'])) {
                    $item = $item['properties'] + ['geometry' => $item['geometry'] ?? null];
                }
                if (is_array($item) && isset($item['name']) && is_scalar($item['name'])) {
                    $items[] = $item;
                }
            }

            if (count($items) > 0) {
                $lists[] = ['key' => $key, 'items' => $items];
            }
        }

        foreach ($node as $childKey => $child) {
            if (is_array($child)) {
                $this->findLists($child, is_string($childKey) ? $childKey : $key, $lists);
            }
        }
    }

    private function coordinates(array $item): array
    {
        $lat = null;
        $lon = null;

        foreach ($item as $key => $value) {
            if (! is_numeric($value) || ! is_string($key)) {
                continue;
            }
            if ($lat === null && preg_match('/(^|_)lat(itude)?$/i', $key)) {
                $lat = (float) $value;
            }
            if ($lon === null && preg_match('/(^|_)(lon|lng|long|longitude)$/i', $key)) {
                $lon = (float) $value;
            }
        }

        // GeoJSON point / [lon, lat] pair
        $pair = $item['geometry']['coordinates'] ?? $item['coordinates'] ?? null;
        if (($lat === null || $lon === null) && is_array($pair) && isset($pair[0], $pair[1]) && is_numeric($pair[0]) && is_numeric($pair[1])) {
            [$lon, $lat] = [(float) $pair[0], (float) $pair[1]];
        }

        return [$lat, $lon];
    }
}
