<?php

namespace App\Http\Controllers;

use App\Models\FareClass;
use App\Models\FareFixedFare;
use App\Models\FareSchedule;
use App\Models\Organization;
use App\Models\Route;
use App\Support\AdminContext;
use App\Support\FareRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Fare schedules (the add-on fare formula per vehicle class) for the web admin.
 *
 * This app reaches Postgres as the database owner, so the row-level rules of migration 052 are enforced
 * here in PHP, from the signed-in admin (AdminContext), never from request input:
 *
 *  - org admin   (routes fares.*, tenant.admin): only their OWN organization's schedules; created
 *    confirmed, organization taken from the session. A forged organization_id / is_confirmed is ignored.
 *  - super admin (routes platform-fares.*, super.admin): every organization's schedules, plus the
 *    REFERENCE scope (organization null, never confirmed). May also create on behalf of an organization,
 *    with an explicit confirmed flag and a mandatory source note.
 *
 * The database does not stop two schedules being in force together for the same organization and class,
 * so the overlap check lives in saveSchedule(). Fare reports and their authors are never read here.
 */
class FareScheduleController extends Controller
{
    public function index(AdminContext $ctx): View
    {
        $this->authorizeTier($ctx);

        $schedules = FareSchedule::query()->visibleTo($ctx)
            ->orderBy('organization_id')->orderBy('fare_class')->orderByDesc('effective_from')->get();

        $data = [
            'schedules' => $schedules,
            'classLabels' => FareClass::query()->pluck('label', 'code')->all(),
            'orgNames' => $ctx->isSuperAdmin() ? Organization::query()->pluck('name', 'id')->all() : [],
            'today' => $this->today(),
            'prefix' => $this->prefix($ctx),
            'fixedFares' => collect(),
            'places' => [],
            'routeCodes' => [],
        ];

        if ($ctx->isOrgAdmin()) {
            $fixed = FareFixedFare::query()->orderByDesc('effective_from')->get();
            $data['fixedFares'] = $fixed;
            $data['places'] = DB::table('route_places')
                ->whereIn('id', $fixed->pluck('from_place_id')->merge($fixed->pluck('to_place_id'))->unique()->all())
                ->pluck('name', 'id')->all();
            $data['routeCodes'] = Route::query()->pluck('code', 'id')->all();
        }

        return view('fares.index', $data);
    }

    public function create(AdminContext $ctx): View
    {
        $this->authorizeTier($ctx);

        return view('fares.create', $this->formData($ctx, new FareSchedule));
    }

    public function store(Request $request, AdminContext $ctx): RedirectResponse
    {
        $this->authorizeTier($ctx);

        return $this->saveSchedule($request, $ctx, new FareSchedule, 'was added');
    }

    public function edit(AdminContext $ctx, string $fare): View
    {
        $this->authorizeTier($ctx);

        return view('fares.edit', $this->formData($ctx, $this->find($ctx, $fare)));
    }

    public function update(Request $request, AdminContext $ctx, string $fare): RedirectResponse
    {
        $this->authorizeTier($ctx);

        return $this->saveSchedule($request, $ctx, $this->find($ctx, $fare), 'was updated');
    }

    /** End a schedule now: its last day becomes today (Asia/Manila). Upcoming and ended ones are refused. */
    public function end(AdminContext $ctx, string $fare): RedirectResponse
    {
        $this->authorizeTier($ctx);
        $schedule = $this->find($ctx, $fare);
        $today = $this->today();
        $back = redirect()->route($this->prefix($ctx).'.index');

        $status = $schedule->status($today);
        if ($status !== 'in force') {
            return $back->with('error', $status === 'upcoming'
                ? 'That schedule has not started yet. Edit its dates instead.'
                : 'That schedule has already ended.');
        }
        if ($schedule->toDate() !== null && $schedule->toDate() <= $today) {
            return $back->with('error', 'That schedule already ends today.');
        }

        $schedule->forceFill(['effective_to' => $today])->save();

        return $back->with('status', 'Fare schedule ended. Its last day is today.');
    }

    private function saveSchedule(Request $request, AdminContext $ctx, FareSchedule $schedule, string $verb): RedirectResponse
    {
        $platform = $ctx->isSuperAdmin();
        $codes = FareClass::active()->pluck('code')->all();
        if ($schedule->exists) {
            $codes[] = $schedule->fare_class; // an existing schedule may keep a class that was retired since
        }

        $rules = FareRules::scheduleRules($codes);
        if ($platform) {
            $rules['organization_id'] = ['nullable', 'uuid', Rule::exists('organizations', 'id')];
            $rules['is_confirmed'] = ['nullable', 'boolean'];
            $rules['source_note'] = ['required_with:organization_id', 'nullable', 'string', 'max:500'];
        }
        $data = $request->validate($rules, [
            'source_note.required_with' => 'A source note is required when entering a schedule on behalf of an organization.',
        ]);
        foreach (['source_note', 'ltfrb_reference', 'ltfrb_effective_date', 'effective_to'] as $k) {
            $data[$k] = isset($data[$k]) && trim((string) $data[$k]) !== '' ? trim((string) $data[$k]) : null;
        }

        // The scope of an existing schedule never changes; a new one takes the session's organization
        // (org admin) or the super admin's explicit choice (blank = reference scope).
        $orgId = $schedule->exists ? $schedule->organization_id : ($platform ? ($data['organization_id'] ?? null) : $ctx->organizationId);
        abort_if(! $platform && $orgId === null, 403);

        // Org admin: always confirmed. Super admin: the explicit flag, and never for the reference scope.
        $confirmed = $orgId !== null && (! $platform || (bool) ($data['is_confirmed'] ?? false));

        $overlap = FareSchedule::query()
            ->where('fare_class', $data['fare_class'])
            ->when($orgId === null, fn ($q) => $q->whereNull('organization_id'), fn ($q) => $q->where('organization_id', $orgId))
            ->when($schedule->exists, fn ($q) => $q->where('id', '!=', $schedule->getKey()))
            ->get()
            ->first(fn (FareSchedule $o) => FareRules::rangesOverlap($data['effective_from'], $data['effective_to'], $o->fromDate(), $o->toDate()));
        if ($overlap !== null) {
            return back()->withInput()->withErrors(['effective_from' => 'These dates overlap another schedule for the same class ('
                .$overlap->fromDate().' to '.($overlap->toDate() ?? 'open ended').'). End that one first or pick other dates.']);
        }

        $schedule->forceFill([
            'organization_id' => $orgId,
            'fare_class' => $data['fare_class'],
            'base_km' => $data['base_km'],
            'base_fare' => $data['base_fare'],
            'per_km' => $data['per_km'],
            'discount_percent' => $data['discount_percent'],
            'rounding_step' => $data['rounding_step'],
            'effective_from' => $data['effective_from'],
            'effective_to' => $data['effective_to'],
            'source_note' => $data['source_note'],
            'ltfrb_reference' => $data['ltfrb_reference'],
            'ltfrb_effective_date' => $data['ltfrb_effective_date'],
            'is_confirmed' => $confirmed,
        ]);
        if (! $schedule->exists) {
            $schedule->forceFill(['created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')]);
        }
        $schedule->save();

        return redirect()->route($this->prefix($ctx).'.index')->with('status', 'Fare schedule '.$verb.'.');
    }

    private function find(AdminContext $ctx, string $id): FareSchedule
    {
        abort_unless(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1, 404);

        return FareSchedule::query()->visibleTo($ctx)->whereKey($id)->firstOrFail();
    }

    private function formData(AdminContext $ctx, FareSchedule $schedule): array
    {
        $classes = FareClass::active();
        if ($schedule->exists && ! $classes->contains('code', $schedule->fare_class)) {
            $classes = $classes->push(FareClass::query()->find($schedule->fare_class))->filter()->values();
        }

        return [
            'schedule' => $schedule,
            'classes' => $classes,
            'organizations' => $ctx->isSuperAdmin() ? Organization::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'prefix' => $this->prefix($ctx),
            'today' => $this->today(),
        ];
    }

    /** Defence in depth behind the route gates: org admin on fares.*, super admin on platform-fares.*. */
    private function authorizeTier(AdminContext $ctx): void
    {
        abort_unless($ctx->isOrgAdmin() || $ctx->isSuperAdmin(), 403);
        FareClass::requireFareTables();
        $onPlatformRoute = str_starts_with((string) request()->route()?->getName(), 'platform-fares.');
        abort_unless($onPlatformRoute === $ctx->isSuperAdmin(), 403);
    }

    private function prefix(AdminContext $ctx): string
    {
        return $ctx->isSuperAdmin() ? 'platform-fares' : 'fares';
    }

    private function today(): string
    {
        return CarbonImmutable::now('Asia/Manila')->format('Y-m-d');
    }
}
