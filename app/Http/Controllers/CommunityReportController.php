<?php

namespace App\Http\Controllers;

use App\Models\CommunityReport;
use App\Models\Organization;
use App\Models\Profile;
use App\Models\Route;
use App\Support\AdminContext;
use App\Support\CommunityReportRules;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Community (ground) reports: moderation for the super admin and official posting for an org admin.
 *
 * This app reaches Postgres as the database owner (Eloquent, no auth.uid()), so the SECURITY DEFINER RPCs
 * of migration 051 are not callable here; the same rules are enforced in PHP (CommunityReportRules).
 *
 *  - index / clear-flags / block / unblock : super_admin only (routes under super.admin).
 *  - create / store                        : org_admin only, for THEIR organization (routes under tenant.admin).
 *  - destroy ("remove")                    : org_admin only on their own organization's official posts
 *    (the organization scope 404s anything else); super_admin on any post.
 *
 * The author of a post is never shown: views get no author field at all. Blocking acts on the hidden
 * author_profile_id, looked up here from the report.
 */
class CommunityReportController extends Controller
{
    public function index(AdminContext $ctx): View
    {
        $now = CarbonImmutable::now('UTC');

        $reports = CommunityReport::query()
            ->select('community_reports.*')
            ->where('status', '!=', 'removed')
            ->where('created_at', '>=', $now->subDays(7)->format('Y-m-d H:i:s'))
            ->selectSub('select count(*) from community_report_flags f where f.report_id = community_reports.id', 'flag_count')
            ->selectSub("select count(*) from community_report_votes v where v.report_id = community_reports.id and v.vote = 'still_true'", 'still_true_count')
            ->selectSub("select count(*) from community_report_votes v where v.report_id = community_reports.id and v.vote = 'not_true'", 'not_true_count')
            ->orderByDesc('flag_count')
            ->orderByDesc('created_at')
            ->get();

        $authorIds = $reports->map(fn (CommunityReport $r) => $r->authorProfileId())->filter()->unique()->all();
        $blocked = $authorIds
            ? Profile::whereIn('id', $authorIds)->whereNotNull('community_blocked_at')->pluck('id')->flip()
            : collect();

        $orgNames = Organization::whereIn('id', $reports->pluck('organization_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        // The view receives plain rows with NO author field: a boolean for "there is an author we can act on"
        // and one for "that author is blocked", nothing that identifies them.
        $rows = $reports->map(fn (CommunityReport $r) => [
            'id' => $r->id,
            'type' => $r->typeLabel(),
            'vehicle_type' => CommunityReportRules::VEHICLE_TYPES[$r->vehicle_type] ?? $r->vehicle_type,
            'detail' => $r->detail,
            'note' => $r->note,
            'status' => $r->status,
            'is_official' => $r->is_official,
            'organization' => $r->organization_id ? ($orgNames[$r->organization_id] ?? 'Unknown organization') : null,
            'created_at' => $r->created_at,
            'expires_at' => $r->expires_at,
            'expired' => $r->expires_at !== null && $r->expires_at->lessThanOrEqualTo($now),
            'flags' => (int) $r->flag_count,
            'still_true' => (int) $r->still_true_count,
            'not_true' => (int) $r->not_true_count,
            'can_block' => ! $r->is_official && $r->authorProfileId() !== null,
            'author_blocked' => $r->authorProfileId() !== null && isset($blocked[$r->authorProfileId()]),
        ])->all();

        return view('community_reports.index', ['rows' => $rows]);
    }

    public function create(AdminContext $ctx): View
    {
        return view('community_reports.create', [
            'mine' => $this->ownOfficialPosts($ctx),
            'routes' => Route::query()->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request, AdminContext $ctx): RedirectResponse
    {
        $data = $request->validate([
            'report_type' => ['required', Rule::in(array_keys(CommunityReportRules::TYPES))],
            'vehicle_type' => ['required', Rule::in(array_keys(CommunityReportRules::VEHICLE_TYPES))],
            'detail' => ['nullable', 'string', 'max:64'],
            'no_trips_hours' => ['nullable', 'integer', 'between:1,24'],
            'note' => ['nullable', 'string', 'max:'.CommunityReportRules::NOTE_MAX],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'route_id' => ['nullable', 'uuid'],
        ]);

        $type = $data['report_type'];
        $observed = CarbonImmutable::now('UTC');
        $detail = isset($data['detail']) && trim($data['detail']) !== '' ? trim($data['detail']) : null;

        if ($type === 'no_trips') {
            // "today" or a number of hours from now; the free-text "until:" form is not accepted from the page.
            $detail = ! empty($data['no_trips_hours'])
                ? CommunityReportRules::noTripsUntil($observed, (int) $data['no_trips_hours'])
                : 'today';
        } elseif (! CommunityReportRules::detailIsValid($type, $detail)) {
            return back()->withInput()->withErrors(['detail' => 'That detail does not fit this report type.']);
        }

        // A route, when given, must be one of this organization's own (the model is org-scoped).
        $routeId = $data['route_id'] ?? null;
        if ($routeId !== null && ! Route::query()->whereKey($routeId)->exists()) {
            return back()->withInput()->withErrors(['route_id' => 'Pick one of your own routes.']);
        }

        try {
            $expires = CommunityReportRules::expiresAt($type, $observed, $detail);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['detail' => $e->getMessage()]);
        }

        // Same per-organization hourly limit as post_community_report.
        $recent = CommunityReport::query()
            ->where('created_at', '>', $observed->subHour()->format('Y-m-d H:i:s'))
            ->count();
        if ($recent >= CommunityReportRules::OFFICIAL_HOURLY_LIMIT) {
            return back()->withInput()->withErrors(['note' => 'Your organization has reached the limit of '.CommunityReportRules::OFFICIAL_HOURLY_LIMIT.' official posts per hour.']);
        }

        $note = isset($data['note']) ? trim($data['note']) : null;

        // organization_id comes from the signed-in admin, never the request (BelongsToOrganization also forces it).
        $report = new CommunityReport;
        $report->forceFill([
            'id' => (string) Str::uuid(),
            'author_profile_id' => $ctx->userId,
            'organization_id' => $ctx->organizationId,
            'is_official' => true,
            'report_type' => $type,
            'vehicle_type' => $data['vehicle_type'],
            'detail' => $detail,
            'note' => $note === '' ? null : $note,
            'latitude' => (float) $data['latitude'],
            'longitude' => (float) $data['longitude'],
            'route_id' => $routeId,
            'observed_at' => $observed->format('Y-m-d H:i:s'),
            'expires_at' => $expires->format('Y-m-d H:i:s'),
            'extensions' => 0,
            'status' => 'live',
            'created_at' => $observed->format('Y-m-d H:i:s'),
        ])->save();

        return redirect()->route('community-reports.create')->with('status', 'Official post published.');
    }

    /** Remove (final: nothing un-removes it). Org admins only reach their own organization's posts. */
    public function destroy(CommunityReport $report): RedirectResponse
    {
        $report->forceFill(['status' => 'removed'])->save();

        return back()->with('status', 'Post removed.');
    }

    /** Super admin: delete the flag rows; a flag-hidden post goes back live only if nothing else hides it. */
    public function clearFlags(CommunityReport $report): RedirectResponse
    {
        DB::transaction(function () use ($report) {
            DB::table('community_report_flags')->where('report_id', $report->id)->delete();

            if ($report->status !== 'hidden') {
                return;
            }
            $authorId = $report->authorProfileId();
            $authorBlocked = $authorId !== null
                && Profile::whereKey($authorId)->whereNotNull('community_blocked_at')->exists();
            $votes = DB::table('community_report_votes')->where('report_id', $report->id)
                ->selectRaw("sum(case when vote = 'not_true' then 1 else 0 end) as n, sum(case when vote = 'still_true' then 1 else 0 end) as s")
                ->first();
            $next = CommunityReportRules::statusAfterClearFlags(
                $report->status, (bool) $report->is_official, $authorBlocked, (int) ($votes->n ?? 0), (int) ($votes->s ?? 0)
            );
            if ($next !== $report->status) {
                CommunityReport::whereKey($report->id)->where('status', 'hidden')->update(['status' => $next]);
            }
        });

        return back()->with('status', 'Flags cleared.');
    }

    /** Super admin: block this post's author (reason required) and hide their live posts. */
    public function block(Request $request, CommunityReport $report): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:'.CommunityReportRules::BLOCK_REASON_MAX],
        ]);
        $reason = trim($data['reason']);
        if ($reason === '') {
            return back()->withErrors(['reason' => 'Give a reason for the block.']);
        }
        $authorId = $this->blockableAuthor($report);
        if ($authorId === null) {
            return back()->withErrors(['reason' => 'This post has no account that can be blocked.']);
        }

        DB::transaction(function () use ($authorId, $reason) {
            $profile = Profile::query()->whereKey($authorId)->first();
            if ($profile === null) {
                return;
            }
            // Keep the original block time if already blocked; the reason is updated.
            DB::table('profiles')->where('id', $authorId)->update([
                'community_blocked_at' => $profile->community_blocked_at ?? now()->utc()->format('Y-m-d H:i:s'),
                'community_block_reason' => $reason,
            ]);
            CommunityReport::where('author_profile_id', $authorId)->where('status', 'live')->update(['status' => 'hidden']);
        });

        return back()->with('status', 'Account blocked from posting; its live posts are hidden.');
    }

    /** Super admin: lift the block. Posts that were hidden stay hidden. */
    public function unblock(CommunityReport $report): RedirectResponse
    {
        $authorId = $this->blockableAuthor($report);
        if ($authorId === null) {
            return back()->withErrors(['reason' => 'This post has no account to unblock.']);
        }
        DB::table('profiles')->where('id', $authorId)->update(['community_blocked_at' => null, 'community_block_reason' => null]);

        return back()->with('status', 'Account unblocked. Hidden posts stay hidden.');
    }

    /** The hidden author of a rider post, or null (deleted account, or an official post by an admin). */
    private function blockableAuthor(CommunityReport $report): ?string
    {
        return $report->is_official ? null : $report->authorProfileId();
    }

    private function ownOfficialPosts(AdminContext $ctx): \Illuminate\Support\Collection
    {
        return CommunityReport::query()
            ->where('is_official', true)
            ->where('status', 'live')
            ->where('expires_at', '>', now()->utc()->format('Y-m-d H:i:s'))
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (CommunityReport $r) => [
                'id' => $r->id,
                'type' => $r->typeLabel(),
                'vehicle_type' => CommunityReportRules::VEHICLE_TYPES[$r->vehicle_type] ?? $r->vehicle_type,
                'detail' => $r->detail,
                'note' => $r->note,
                'expires_at' => $r->expires_at,
            ]);
    }
}
