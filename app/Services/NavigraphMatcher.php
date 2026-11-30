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
        foreach ($lists[0]['items'] as $item) {
            $name = trim((string) $item['name']);
            if ($name === '' || isset($gates[strtoupper($name)])) {
                continue;
            }

            [$lat, $lon] = $this->coordinates($item);
            $gates[strtoupper($name)] = ['name' => $name, 'lat' => $lat, 'lon' => $lon];
        }

        return $gates === [] ? null : array_values($gates);
    }

    /**
     * Suggest a Navigraph name for every bay.
     *
     * @param  array  $bays  [bayCode => ['lat' => , 'lon' => , 'current' => ?string]]
     * @param  array  $gates  from parseGates
     * @param  array|null  $arinc  optional second list (ARINC) - only used to flag names it doesn't have
     * @return array [bayCode => ['name' => ?string, 'method' => current|exact|normalised|nearest|none, 'distance' => ?int,
     *               'in_list' => bool, 'in_arinc' => ?bool, 'duplicate' => bool]]
     */
    public function match(array $bays, array $gates, ?array $arinc = null): array
    {
        $byName = [];
        $byNormalised = [];
        foreach ($gates as $gate) {
            $byName[strtoupper($gate['name'])] = $gate;
            $byNormalised[self::normalise($gate['name'])][] = $gate;
        }

        $arincNames = $arinc === null ? null : array_flip(array_map(fn ($gate) => strtoupper($gate['name']), $arinc));

        $rows = [];
        foreach ($bays as $bayCode => $bay) {
            $bayCode = (string) $bayCode;
            $current = trim((string) ($bay['current'] ?? ''));
            $name = null;
            $method = 'none';
            $distance = null;

            if ($current !== '' && isset($byName[strtoupper($current)])) {
                [$name, $method] = [$byName[strtoupper($current)]['name'], 'current'];
            } elseif (isset($byName[strtoupper($bayCode)])) {
                [$name, $method] = [$byName[strtoupper($bayCode)]['name'], 'exact'];
            } elseif (count($byNormalised[self::normalise($bayCode)] ?? []) === 1) {
                [$name, $method] = [$byNormalised[self::normalise($bayCode)][0]['name'], 'normalised'];
            } elseif (($nearest = $this->nearest($bay, $gates)) !== null) {
                [$name, $method, $distance] = [$nearest['name'], 'nearest', $nearest['distance']];
            } elseif ($current !== '') {
                // Keep a name already in the file even though this list doesn't have it
                [$name, $method] = [$current, 'current'];
            }

            $rows[$bayCode] = [
                'name' => $name,
                'method' => $method,
                'distance' => $distance,
                'in_list' => $name !== null && isset($byName[strtoupper($name)]),
                'in_arinc' => $name === null || $arincNames === null ? null : isset($arincNames[strtoupper($name)]),
                'duplicate' => false,
            ];
        }

        // The same Navigraph name suggested for more than one bay
        $counts = array_count_values(array_map('strtoupper', array_filter(array_column($rows, 'name'))));
        foreach ($rows as &$row) {
            $row['duplicate'] = $row['name'] !== null && $counts[strtoupper($row['name'])] > 1;
        }

        return $rows;
    }

    /**
     * Navigraph stands no OzBays bay was matched to - candidates for new bays.
     * [['name', 'lat', 'lon', 'bay' => suggested bay code, 'clash' => bool (a bay with that code already exists)]]
     */
    public function unmatchedGates(array $rows, array $gates, array $existingBayCodes): array
    {
        $used = array_flip(array_map('strtoupper', array_filter(array_column($rows, 'name'))));
        $existing = array_flip(array_map(fn ($code) => strtoupper((string) $code), $existingBayCodes));

        $missing = [];
        foreach ($gates as $gate) {
            if (isset($used[strtoupper($gate['name'])])) {
                continue;
            }

            $bay = strtoupper(preg_replace('/\s+/', '', $gate['name']));
            $missing[] = $gate + ['bay' => $bay, 'clash' => isset($existing[$bay])];
        }

        usort($missing, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));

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

    private function nearest(array $bay, array $gates): ?array
    {
        if (! is_numeric($bay['lat'] ?? null) || ! is_numeric($bay['lon'] ?? null)) {
            return null;
        }

        $best = null;
        foreach ($gates as $gate) {
            if ($gate['lat'] === null || $gate['lon'] === null) {
                continue;
            }

            $metres = $this->metres((float) $bay['lat'], (float) $bay['lon'], $gate['lat'], $gate['lon']);
            if ($metres <= self::NEAREST_METRES && ($best === null || $metres < $best['distance'])) {
                $best = ['name' => $gate['name'], 'distance' => (int) round($metres)];
            }
        }

        return $best;
    }

    private function metres(float $lat1, float $lon1, float $lat2, float $lon2): float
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
