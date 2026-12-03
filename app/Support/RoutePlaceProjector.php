<?php

namespace App\Support;

use App\Models\Route;
use App\Models\RoutePlace;
use App\Models\Terminal;
use Illuminate\Support\Facades\DB;

/**
 * Distance of a place along a route polyline. A polyline is `[[lat, lng], ...]` (the route_geometry
 * order, NOT GeoJSON). Segment lengths use haversine; the nearest-point search per segment uses a
 * local equirectangular plane, which is exact enough over a few kilometres per segment. Pure maths
 * plus two database helpers (recompute, ensure terminals). No bcmath.
 */
class RoutePlaceProjector
{
    private const EARTH_RADIUS_M = 6371000.0;

    /** Metres from the start of the polyline to the point on it nearest to (lat, lng), clamped to 0..length. */
    public function distanceAlong(array $polyline, float $lat, float $lng): int
    {
        return $this->locate($polyline, $lat, $lng)[0];
    }

    /**
     * Where a point falls against the polyline: [metres along it (0..length), metres from it to the nearest point].
     *
     * @return array{0: int, 1: float}
     */
    public function locate(array $polyline, float $lat, float $lng): array
    {
        $n = count($polyline);
        if ($n < 2) {
            return [0, INF];
        }

        $cum = 0.0;
        $bestDist = INF;
        $bestAlong = 0.0;
        for ($i = 1; $i < $n; $i++) {
            [$aLat, $aLng] = [(float) $polyline[$i - 1][0], (float) $polyline[$i - 1][1]];
            [$bLat, $bLng] = [(float) $polyline[$i][0], (float) $polyline[$i][1]];
            $segLen = $this->haversine($aLat, $aLng, $bLat, $bLng);

            // Local plane in metres, origin at the segment start.
            $k = self::EARTH_RADIUS_M * M_PI / 180.0;
            $cosLat = cos(deg2rad(($aLat + $bLat) / 2));
            $bx = ($bLng - $aLng) * $cosLat * $k;
            $by = ($bLat - $aLat) * $k;
            $px = ($lng - $aLng) * $cosLat * $k;
            $py = ($lat - $aLat) * $k;
            $len2 = $bx * $bx + $by * $by;
            $t = $len2 > 0.0 ? max(0.0, min(1.0, ($px * $bx + $py * $by) / $len2)) : 0.0;
            $dist = hypot($px - $t * $bx, $py - $t * $by);

            if ($dist < $bestDist - 1e-6) { // a tie (within a micrometre) keeps the earlier segment
                $bestDist = $dist;
                $bestAlong = $cum + $t * $segLen;
            }
            $cum += $segLen;
        }

        return [(int) max(0, min($this->lengthMetres($polyline), (int) round($bestAlong))), $bestDist];
    }

    public function lengthMetres(array $polyline): int
    {
        $sum = 0.0;
        for ($i = 1, $n = count($polyline); $i < $n; $i++) {
            $sum += $this->haversine((float) $polyline[$i - 1][0], (float) $polyline[$i - 1][1], (float) $polyline[$i][0], (float) $polyline[$i][1]);
        }

        return (int) round($sum);
    }

    /**
     * Recompute distance_m for every place of one route (used after the polyline changes). Terminals are
     * pinned: the route's origin terminal to 0 and its destination to the polyline length (matched by
     * name; any other terminal-kind place goes to whichever end it lies nearer). Returns the number of
     * places processed; 0 and no change when the route has no polyline.
     */
    public function recomputeRoute(string $routeId): int
    {
        $polyline = $this->polylineOf($routeId);
        if ($polyline === null) {
            return 0;
        }
        $length = $this->lengthMetres($polyline);
        [$origin, $dest] = $this->terminalNames($routeId);

        $places = DB::table('route_places')->where('route_id', $routeId)->get(['id', 'name', 'latitude', 'longitude', 'kind', 'distance_m']);
        foreach ($places as $p) {
            $along = $this->distanceAlong($polyline, (float) $p->latitude, (float) $p->longitude);
            if ($p->kind === 'terminal') {
                $name = mb_strtolower(trim((string) $p->name));
                if ($origin !== null && $name === $origin) {
                    $along = 0;
                } elseif ($dest !== null && $name === $dest) {
                    $along = $length;
                } else {
                    $along = $along * 2 < $length ? 0 : $length;
                }
            }
            if ((int) $p->distance_m !== $along) {
                DB::table('route_places')->where('id', $p->id)->update(['distance_m' => $along]);
            }
        }

        return $places->count();
    }

    /**
     * Make sure the route's origin and destination terminals exist as places (kind terminal, distance 0 and
     * the polyline length). Idempotent: an existing place of the same name (any case) is only pinned.
     * Returns the number of places created; null when the route has no polyline.
     */
    public function ensureTerminals(Route $route): ?int
    {
        $polyline = $this->polylineOf($route->id);
        if ($polyline === null) {
            return null;
        }
        $length = $this->lengthMetres($polyline);
        $created = 0;

        foreach ([[$route->origin_terminal_id, 0], [$route->destination_terminal_id, $length]] as [$terminalId, $pin]) {
            $terminal = $terminalId ? Terminal::query()->whereKey($terminalId)->first() : null;
            if (! $terminal || $terminal->latitude === null || $terminal->longitude === null) {
                continue;
            }
            $name = trim((string) $terminal->name);
            $existing = DB::table('route_places')->where('route_id', $route->id)
                ->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first(['id']);
            if ($existing) {
                DB::table('route_places')->where('id', $existing->id)->update(['kind' => 'terminal', 'distance_m' => $pin]);

                continue;
            }
            (new RoutePlace)->forceFill([
                'route_id' => $route->id,
                'organization_id' => $route->organization_id,
                'name' => $name,
                'latitude' => $terminal->latitude,
                'longitude' => $terminal->longitude,
                'distance_m' => $pin,
                'kind' => 'terminal',
                'is_hidden' => false,
                'source' => 'admin',
            ])->save();
            $created++;
        }

        return $created;
    }

    /** The route's stored polyline as [[lat,lng],...], or null when there is none (or it is unusable). */
    public function polylineOf(string $routeId): ?array
    {
        $raw = DB::table('route_geometry')->where('route_id', $routeId)->value('points');
        $points = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($points) && count($points) >= 2 ? $points : null;
    }

    /** @return array{0: ?string, 1: ?string} lower-cased origin and destination terminal names */
    private function terminalNames(string $routeId): array
    {
        $r = DB::table('routes')->where('id', $routeId)->first(['origin_terminal_id', 'destination_terminal_id']);
        $name = fn ($id) => $id ? ($n = DB::table('terminals')->where('id', $id)->value('name')) !== null ? mb_strtolower(trim((string) $n)) : null : null;

        return $r ? [$name($r->origin_terminal_id), $name($r->destination_terminal_id)] : [null, null];
    }

    private function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $a = sin(($p2 - $p1) / 2) ** 2 + cos($p1) * cos($p2) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return self::EARTH_RADIUS_M * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
