<?php

namespace App\Http\Controllers;

use App\Models\FareClass;
use App\Models\FareFixedFare;
use App\Models\Route;
use App\Support\AdminContext;
use App\Support\FareRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Fixed fares (a provider-entered fare for one place pair on one route). Org admin only: the routes sit
 * behind tenant.admin and the model is organization-scoped, so another organization's row is a 404.
 * The route must be one of the admin's own; both places must belong to that route, be different and not
 * hidden. Regular fare required, discounted optional (never above the regular fare).
 */
class FareFixedFareController extends Controller
{
    public function create(AdminContext $ctx): View
    {
        abort_unless($ctx->isOrgAdmin(), 403);
        FareClass::requireFareTables();

        return view('fares.fixed.create', $this->formData(new FareFixedFare));
    }

    public function store(Request $request, AdminContext $ctx): RedirectResponse
    {
        abort_unless($ctx->isOrgAdmin(), 403);
        FareClass::requireFareTables();

        return $this->save($request, $ctx, new FareFixedFare, 'was added');
    }

    public function edit(AdminContext $ctx, string $fixed): View
    {
        abort_unless($ctx->isOrgAdmin(), 403);
        FareClass::requireFareTables();

        return view('fares.fixed.edit', $this->formData($this->find($fixed)));
    }

    public function update(Request $request, AdminContext $ctx, string $fixed): RedirectResponse
    {
        abort_unless($ctx->isOrgAdmin(), 403);
        FareClass::requireFareTables();

        return $this->save($request, $ctx, $this->find($fixed), 'was updated');
    }

    public function destroy(AdminContext $ctx, string $fixed): RedirectResponse
    {
        abort_unless($ctx->isOrgAdmin(), 403);
        FareClass::requireFareTables();
        $this->find($fixed)->delete();

        return redirect()->route('fares.index')->with('status', 'Fixed fare removed.');
    }

    private function save(Request $request, AdminContext $ctx, FareFixedFare $fare, string $verb): RedirectResponse
    {
        $codes = FareClass::active()->pluck('code')->all();
        if ($fare->exists) {
            $codes[] = $fare->fare_class;
        }
        $data = $request->validate(FareRules::fixedFareRules($codes));
        $data['discounted_fare'] = isset($data['discounted_fare']) && $data['discounted_fare'] !== '' ? $data['discounted_fare'] : null;
        $data['effective_to'] = isset($data['effective_to']) && $data['effective_to'] !== '' ? $data['effective_to'] : null;

        $fail = fn (string $field, string $msg) => back()->withInput()->withErrors([$field => $msg]);

        if ($data['discounted_fare'] !== null && FareRules::cmp($data['discounted_fare'], $data['regular_fare']) > 0) {
            return $fail('discounted_fare', 'The discounted fare cannot be more than the regular fare.');
        }
        // Org-scoped: only the admin's own routes exist for this query.
        if (! Route::query()->whereKey($data['route_id'])->exists()) {
            return $fail('route_id', 'Pick one of your own routes.');
        }
        $valid = DB::table('route_places')
            ->where('route_id', $data['route_id'])->where('organization_id', $ctx->organizationId)->where('is_hidden', false)
            ->whereIn('id', [$data['from_place_id'], $data['to_place_id']])->count();
        if ($valid !== 2) {
            return $fail('to_place_id', 'Both places must be visible places of the chosen route.');
        }

        // The pair is unordered for lookup (From/To swap), so a reversed pair counts as the same pair.
        // Two fares for one pair and class may not share a day, or the app could show the old one.
        $overlap = FareFixedFare::query()
            ->where('route_id', $data['route_id'])->where('fare_class', $data['fare_class'])
            ->where(fn ($q) => $q
                ->where(fn ($p) => $p->where('from_place_id', $data['from_place_id'])->where('to_place_id', $data['to_place_id']))
                ->orWhere(fn ($p) => $p->where('from_place_id', $data['to_place_id'])->where('to_place_id', $data['from_place_id'])))
            ->when($fare->exists, fn ($q) => $q->where('id', '!=', $fare->getKey()))
            ->get()
            ->first(fn (FareFixedFare $o) => FareRules::rangesOverlap($data['effective_from'], $data['effective_to'], $o->fromDate(), $o->toDate()));
        if ($overlap !== null) {
            return $fail('effective_from', 'The dates overlap another fixed fare for this pair of places and class ('
                .$overlap->fromDate().' to '.($overlap->toDate() ?? 'open ended').'). End that one first or pick other dates.');
        }

        $fare->forceFill([
            'organization_id' => $ctx->organizationId,
            'route_id' => $data['route_id'],
            'from_place_id' => $data['from_place_id'],
            'to_place_id' => $data['to_place_id'],
            'fare_class' => $data['fare_class'],
            'regular_fare' => $data['regular_fare'],
            'discounted_fare' => $data['discounted_fare'],
            'effective_from' => $data['effective_from'],
            'effective_to' => $data['effective_to'],
        ])->save();

        return redirect()->route('fares.index')->with('status', 'Fixed fare '.$verb.'.');
    }

    private function find(string $id): FareFixedFare
    {
        abort_unless(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1, 404);

        return FareFixedFare::query()->whereKey($id)->firstOrFail();
    }

    private function formData(FareFixedFare $fare): array
    {
        $routes = Route::query()->orderBy('code')->get(['id', 'code', 'name']);
        $places = DB::table('route_places')->whereIn('route_id', $routes->pluck('id')->all())
            ->where('is_hidden', false)->orderBy('route_id')->orderBy('distance_m')->get(['id', 'route_id', 'name']);

        return ['fare' => $fare, 'routes' => $routes, 'places' => $places, 'classes' => FareClass::active()];
    }
}
