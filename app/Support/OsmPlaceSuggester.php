<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Suggests places (villages, barangays, towns) near a route polyline from OpenStreetMap, through the
 * public Overpass API. Server-side only, never saved here: the caller shows a preview and imports only
 * what an admin ticks. Coverage in Samar is patchy, so this is a starting point, not the full list.
 * Map data (c) OpenStreetMap contributors, ODbL.
 */
class OsmPlaceSuggester
{
    /** Same rule the AMOEC seed used: place nodes within this many metres of the route. */
    public const CORRIDOR_M = 1000;

    /** A candidate this close to a terminal is the terminal itself. */
    private const TERMINAL_RADIUS_M = 150;

    private const CACHE_SECONDS = 600;

    private const ENDPOINTS = [
        'https://overpass-api.de/api/interpreter',
        'https://overpass.kumi.systems/api/interpreter',
    ];

    public function __construct(private readonly RoutePlaceProjector $projector) {}

    /**
     * @param  array  $polyline  [[lat,lng],...]
     * @param  array  $existing  rows of [name, kind, latitude, longitude] already on the route
     * @return array<int, array{id: int, name: string, type: string, latitude: float, longitude: float, distance_m: int, offset_m: int}>
     *
     * @throws \RuntimeException when Overpass is unreachable or answers with an error
     */
    public function suggest(string $routeId, array $polyline, array $existing): array
    {
        $key = 'osm-places:'.$routeId.':'.md5(json_encode($polyline));
        $nodes = Cache::get($key);
        if ($nodes === null) {
            $nodes = $this->fetch($polyline);
            Cache::put($key, $nodes, self::CACHE_SECONDS);
        }

        $taken = [];
        $terminals = [];
        foreach ($existing as $e) {
            $taken[mb_strtolower(trim((string) $e->name))] = true;
            if ($e->kind === 'terminal') {
                $terminals[] = [(float) $e->latitude, (float) $e->longitude];
            }
        }

        $best = []; // lower-cased name => candidate
        foreach ($nodes as $n) {
            $name = trim((string) $n['name']);
            $lower = mb_strtolower($name);
            if ($name === '' || mb_strlen($name) > 120 || isset($taken[$lower])) {
                continue;
            }
            [$along, $offset] = $this->projector->locate($polyline, $n['lat'], $n['lng']);
            if ($offset > self::CORRIDOR_M) {
                continue;
            }
            foreach ($terminals as [$tLat, $tLng]) {
                if ($this->metres($n['lat'], $n['lng'], $tLat, $tLng) <= self::TERMINAL_RADIUS_M) {
                    continue 2;
                }
            }
            if (! isset($best[$lower]) || $offset < $best[$lower]['offset_m']) {
                $best[$lower] = [
                    'id' => $n['id'], 'name' => $name, 'type' => $n['type'], 'latitude' => $n['lat'], 'longitude' => $n['lng'],
                    'distance_m' => $along, 'offset_m' => (int) round($offset),
                ];
            }
        }
        $list = array_values($best);
        usort($list, fn ($a, $b) => $a['distance_m'] <=> $b['distance_m'] ?: strcmp($a['name'], $b['name']));

        return $list;
    }

    /** @return array<int, array{id: int, name: string, type: string, lat: float, lng: float}> */
    private function fetch(array $polyline): array
    {
        $query = '[out:json][timeout:25];node["place"~"^(village|hamlet|suburb|neighbourhood|town)$"]["name"]'
            .'(around:'.self::CORRIDOR_M.','.$this->coordinateList($polyline).');out;';

        $last = 'no response';
        foreach (self::ENDPOINTS as $url) {
            try {
                $res = Http::asForm()->withHeaders(['User-Agent' => 'SamarGoAdmin/1.0 (transport co-op route tool)', 'Accept' => '*/*'])->timeout(35)->post($url, ['data' => $query]);
            } catch (\Throwable $e) {
                $last = 'connection failed';

                continue;
            }
            if (! $res->successful() || ! is_array($res->json('elements'))) {
                $last = 'HTTP '.$res->status();

                continue;
            }
            $out = [];
            foreach ($res->json('elements') as $el) {
                if (($el['type'] ?? null) !== 'node' || ! isset($el['id'], $el['lat'], $el['lon'], $el['tags']['name'])) {
                    continue;
                }
                $out[] = ['id' => (int) $el['id'], 'name' => (string) $el['tags']['name'], 'type' => (string) ($el['tags']['place'] ?? 'place'),
                    'lat' => (float) $el['lat'], 'lng' => (float) $el['lon']];
            }

            return $out;
        }

        throw new \RuntimeException('OpenStreetMap lookup failed ('.$last.')');
    }

    /** The polyline thinned to a point at least every 400 m, as "lat,lng,lat,lng" for Overpass. */
    private function coordinateList(array $polyline): string
    {
        $kept = [$polyline[0]];
        $acc = 0.0;
        $count = count($polyline);
        for ($i = 1; $i < $count; $i++) {
            $acc += $this->metres((float) $polyline[$i - 1][0], (float) $polyline[$i - 1][1], (float) $polyline[$i][0], (float) $polyline[$i][1]);
            if ($acc >= 400 || $i === $count - 1) {
                $kept[] = $polyline[$i];
                $acc = 0.0;
            }
        }

        return implode(',', array_map(fn ($p) => round((float) $p[0], 5).','.round((float) $p[1], 5), $kept));
    }

    private function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $a = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 6371000.0 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
