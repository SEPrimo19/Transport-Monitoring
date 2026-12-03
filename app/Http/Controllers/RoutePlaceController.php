<?php

namespace App\Http\Controllers;

use App\Models\FareClass;
use App\Models\Route;
use App\Models\RoutePlace;
use App\Support\OsmPlaceSuggester;
use App\Support\RoutePlaceProjector;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The places along one route (barangays, villages, terminals) with their distance along the route
 * polyline. Org admin only (tenant.admin): the {route} binding and the model are organization-scoped,
 * so another organization's route or place is a 404. A super admin has no routes screen either, so
 * there is no platform variant. Distances are computed by {@see RoutePlaceProjector}, never typed.
 * Rider fare reports are only ever COUNTED here; the author column is never read.
 */
class RoutePlaceController extends Controller
{
    /** Polyline length may differ from routes.distance_km by this share before we warn. */
    private const LENGTH_WARN_SHARE = 0.03;

    public function index(Route $route, RoutePlaceProjector $projector): View
    {
        FareClass::requireFareTables();

        $polyline = $projector->polylineOf($route->id);
        $length = $polyline ? $projector->lengthMetres($polyline) : null;
        $routeM = $route->distance_km !== null ? (float) $route->distance_km * 1000 : 0.0;
        $mismatch = $length !== null && $routeM > 0 && abs($length - $routeM) / $routeM > self::LENGTH_WARN_SHARE;

        return view('places.index', [
            'route' => $route,
            'places' => RoutePlace::query()->where('route_id', $route->id)->orderBy('distance_m')->orderBy('name')->get(),
            'hasPolyline' => $polyline !== null,
            'polyline' => $polyline,
            'lengthM' => $length,
            'mismatch' => $mismatch,
        ]);
    }

    public function store(Request $request, Route $route, RoutePlaceProjector $projector): RedirectResponse
    {
        FareClass::requireFareTables();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $name = trim($data['name']);
        if ($name === '') {
            return back()->withInput()->withErrors(['name' => 'Enter a name.']);
        }
        $polyline = $projector->polylineOf($route->id);
        if ($polyline === null) {
            return back()->withInput()->withErrors(['name' => 'This route has no polyline yet, so a distance cannot be worked out. Draw the polyline first.']);
        }
        if ($this->nameTaken($route, $name, null)) {
            return back()->withInput()->withErrors(['name' => 'This route already has a place with that name.']);
        }

        (new RoutePlace)->forceFill([
            'route_id' => $route->id,
            'organization_id' => $route->organization_id,
            'name' => $name,
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'distance_m' => $projector->distanceAlong($polyline, (float) $data['latitude'], (float) $data['longitude']),
            'kind' => 'place',
            'is_hidden' => false,
            'source' => 'admin',
        ])->save();

        return redirect()->route('places.index', $route)->with('status', 'Place added.');
    }

    public function update(Request $request, Route $route, string $place): RedirectResponse
    {
        FareClass::requireFareTables();
        $row = $this->find($route, $place);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $name = trim($data['name']);
        if ($name === '') {
            return back()->withInput()->withErrors(['name' => 'Enter a name.']);
        }
        if ($this->nameTaken($route, $name, $row->getKey())) {
            return back()->withInput()->withErrors(['name' => 'This route already has a place with that name.']);
        }
        $row->forceFill(['name' => $name])->save();

        return redirect()->route('places.index', $route)->with('status', 'Place renamed.');
    }

    public function visibility(Route $route, string $place): RedirectResponse
    {
        FareClass::requireFareTables();
        $row = $this->find($route, $place);
        $row->forceFill(['is_hidden' => ! $row->is_hidden])->save();

        return redirect()->route('places.index', $route)->with('status', $row->is_hidden ? 'Place hidden from pickers.' : 'Place shown again.');
    }

    public function destroy(Route $route, string $place): RedirectResponse
    {
        FareClass::requireFareTables();
        $row = $this->find($route, $place);
        $message = 'This place has rider fare reports, so it cannot be deleted. Hide it instead.';

        // Count only: the author column of a fare report is never read.
        $reports = DB::table('fare_reports')
            ->where(fn ($q) => $q->where('from_place_id', $row->getKey())->orWhere('to_place_id', $row->getKey()))
            ->count();
        if ($reports > 0) {
            return redirect()->route('places.index', $route)->with('error', $message);
        }

        try {
            $row->delete();
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23503') { // a report arrived in between
                return redirect()->route('places.index', $route)->with('error', $message);
            }
            throw $e;
        }

        return redirect()->route('places.index', $route)->with('status', 'Place deleted.');
    }

    public function recompute(Route $route, RoutePlaceProjector $projector): RedirectResponse
    {
        FareClass::requireFareTables();
        if ($projector->polylineOf($route->id) === null) {
            return redirect()->route('places.index', $route)->with('error', 'This route has no polyline, so there is nothing to measure against.');
        }
        $n = $projector->recomputeRoute($route->id);

        return redirect()->route('places.index', $route)->with('status', "Distances recomputed for {$n} ".($n === 1 ? 'place' : 'places').'.');
    }

    public function terminals(Route $route, RoutePlaceProjector $projector): RedirectResponse
    {
        FareClass::requireFareTables();
        $created = $projector->ensureTerminals($route);
        if ($created === null) {
            return redirect()->route('places.index', $route)->with('error', 'This route has no polyline, so the terminals cannot be placed on it.');
        }

        return redirect()->route('places.index', $route)->with('status', $created > 0
            ? "Added {$created} terminal ".($created === 1 ? 'place' : 'places').' and pinned the terminals to the route ends.'
            : 'Terminals are already in place and pinned to the route ends.');
    }

    /** Preview of OpenStreetMap places near the route. Nothing is saved until the admin ticks and imports. */
    public function suggest(Route $route, RoutePlaceProjector $projector, OsmPlaceSuggester $osm): View|RedirectResponse
    {
        FareClass::requireFareTables();
        $result = $this->osmCandidates($route, $projector, $osm);
        if (is_string($result)) {
            return redirect()->route('places.index', $route)->with('error', $result);
        }

        return view('places.suggest', ['route' => $route, 'candidates' => $result, 'corridorM' => OsmPlaceSuggester::CORRIDOR_M]);
    }

    public function import(Request $request, Route $route, RoutePlaceProjector $projector, OsmPlaceSuggester $osm): RedirectResponse
    {
        FareClass::requireFareTables();
        $picked = array_map('strval', (array) $request->input('pick', []));
        if ($picked === []) {
            return redirect()->route('places.index', $route)->with('error', 'Nothing was ticked, so nothing was imported.');
        }
        $result = $this->osmCandidates($route, $projector, $osm);
        if (is_string($result)) {
            return redirect()->route('places.index', $route)->with('error', $result);
        }

        $added = 0;
        foreach ($result as $c) {
            if (! in_array((string) $c['id'], $picked, true) || $this->nameTaken($route, $c['name'], null)) {
                continue;
            }
            (new RoutePlace)->forceFill([
                'route_id' => $route->id,
                'organization_id' => $route->organization_id,
                'name' => $c['name'],
                'latitude' => $c['latitude'],
                'longitude' => $c['longitude'],
                'distance_m' => $c['distance_m'],
                'kind' => 'place',
                'is_hidden' => false,
                'source' => 'osm',
            ])->save();
            $added++;
        }

        return redirect()->route('places.index', $route)->with('status', $added > 0
            ? "Imported {$added} ".($added === 1 ? 'place' : 'places').' from OpenStreetMap.'
            : 'Nothing new to import: those places were already on the route.');
    }

    /** Copy this route's places onto the opposite-direction route, distances measured on its own polyline. */
    public function reverse(Route $route, RoutePlaceProjector $projector): RedirectResponse
    {
        FareClass::requireFareTables();
        $back = $route->origin_terminal_id && $route->destination_terminal_id
            ? Route::query()->where('id', '!=', $route->id)
                ->where('origin_terminal_id', $route->destination_terminal_id)
                ->where('destination_terminal_id', $route->origin_terminal_id)
                ->orderBy('code')->first()
            : null;
        if (! $back) {
            return redirect()->route('places.index', $route)->with('error', 'No reverse route found. It needs the opposite direction, with this route\'s terminals swapped.');
        }
        $polyline = $projector->polylineOf($back->id);
        if ($polyline === null) {
            return redirect()->route('places.index', $route)->with('error', "The reverse route {$back->code} has no polyline yet. Draw it first.");
        }

        $copied = 0;
        DB::transaction(function () use ($route, $back, $polyline, $projector, &$copied) {
            $projector->ensureTerminals($back);
            $places = RoutePlace::query()->where('route_id', $route->id)->where('kind', '!=', 'terminal')->orderBy('distance_m')->get();
            foreach ($places as $p) {
                if ($this->nameTaken($back, $p->name, null)) {
                    continue;
                }
                (new RoutePlace)->forceFill([
                    'route_id' => $back->id,
                    'organization_id' => $back->organization_id,
                    'name' => $p->name,
                    'latitude' => $p->latitude,
                    'longitude' => $p->longitude,
                    'distance_m' => $projector->distanceAlong($polyline, $p->latitude, $p->longitude),
                    'kind' => 'place',
                    'is_hidden' => $p->is_hidden,
                    'source' => $p->source,
                ])->save();
                $copied++;
            }
        });

        return redirect()->route('places.index', $back)->with('status', "Copied {$copied} ".($copied === 1 ? 'place' : 'places')." from {$route->code}. Terminals are pinned to the ends.");
    }

    /** Candidates, or an error message string when the route has no polyline or OpenStreetMap is unreachable. */
    private function osmCandidates(Route $route, RoutePlaceProjector $projector, OsmPlaceSuggester $osm): array|string
    {
        $polyline = $projector->polylineOf($route->id);
        if ($polyline === null) {
            return 'This route has no polyline yet, so nearby places cannot be worked out. Draw it first.';
        }
        $existing = DB::table('route_places')->where('route_id', $route->id)->get(['name', 'kind', 'latitude', 'longitude'])->all();
        try {
            return $osm->suggest($route->id, $polyline, $existing);
        } catch (\RuntimeException $e) {
            return 'OpenStreetMap did not answer in time (it is a free public service and is sometimes busy). Nothing was changed. Try again in a minute, or add places by hand.';
        }
    }

    private function nameTaken(Route $route, string $name, ?string $exceptId): bool
    {
        return RoutePlace::query()->where('route_id', $route->id)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    /** A place of THIS route (and so of this organization); anything else is a 404. */
    private function find(Route $route, string $id): RoutePlace
    {
        abort_unless(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1, 404);

        return RoutePlace::query()->where('route_id', $route->id)->whereKey($id)->firstOrFail();
    }
}
