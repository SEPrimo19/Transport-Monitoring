<?php

namespace Tests\Feature;

use App\Models\CommunityReport;
use App\Support\CommunityReportRules;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\TwoCooperativeFixture;
use Tests\TestCase;

/**
 * Community (ground) report moderation and official posting, end to end on a private in-memory
 * SQLite database. Mirrors migration 051's moderate_community_report / set_community_block.
 */
class CommunityReportModerationTest extends TestCase
{
    use TwoCooperativeFixture;

    private string $authorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();

        Schema::table('profiles', function (Blueprint $b) {
            $b->string('community_blocked_at')->nullable();
            $b->string('community_block_reason')->nullable();
        });
        Schema::create('community_reports', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('author_profile_id')->nullable();
            $b->string('organization_id')->nullable();
            $b->boolean('is_official')->default(false);
            $b->string('report_type');
            $b->string('vehicle_type');
            $b->string('detail')->nullable();
            $b->string('note')->nullable();
            $b->float('latitude');
            $b->float('longitude');
            $b->string('route_id')->nullable();
            $b->string('observed_at');
            $b->string('expires_at');
            $b->integer('extensions')->default(0);
            $b->string('status')->default('live');
            $b->string('created_at');
        });
        Schema::create('community_report_votes', function (Blueprint $b) {
            $b->string('report_id');
            $b->string('voter_profile_id');
            $b->string('vote');
            $b->string('created_at')->nullable();
        });
        Schema::create('community_report_flags', function (Blueprint $b) {
            $b->string('report_id');
            $b->string('flagger_profile_id');
            $b->string('created_at')->nullable();
        });

        $this->authorId = (string) Str::uuid();
        DB::table('profiles')->insert(['id' => $this->authorId, 'full_name' => 'Secret Rider', 'role' => 'passenger', 'organization_id' => null]);
        DB::table('auth.users')->insert(['id' => $this->authorId, 'email' => 'secret.rider@example.test']);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
        parent::tearDown();
    }

    private function seedPost(array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('community_reports')->insert($extra + [
            'id' => $id, 'author_profile_id' => $this->authorId, 'organization_id' => null, 'is_official' => false,
            'report_type' => 'long_wait', 'vehicle_type' => 'bus', 'detail' => null, 'note' => 'waiting a while',
            'latitude' => 12.5, 'longitude' => 124.3,
            'observed_at' => now()->utc()->subMinutes(5)->format('Y-m-d H:i:s'),
            'expires_at' => now()->utc()->addMinutes(25)->format('Y-m-d H:i:s'),
            'status' => 'live', 'created_at' => now()->utc()->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function flag(string $reportId, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            DB::table('community_report_flags')->insert(['report_id' => $reportId, 'flagger_profile_id' => (string) Str::uuid()]);
        }
    }

    private function postStatus(string $id): string
    {
        return DB::table('community_reports')->where('id', $id)->value('status');
    }

    public function test_super_admin_sees_flagged_and_hidden_posts(): void
    {
        $this->seedPost(['note' => 'plain live post']);
        $this->seedPost(['status' => 'hidden', 'note' => 'a hidden post']);
        $flagged = $this->seedPost(['note' => 'a flagged post']);
        $this->flag($flagged, 2);
        $this->seedPost(['organization_id' => $this->orgA, 'is_official' => true, 'note' => 'official notice']);
        $this->actAs('super_admin', null);

        $this->get(route('community-reports.index'))->assertOk()
            ->assertSee('plain live post')
            ->assertSee('a hidden post')
            ->assertSee('a flagged post')
            ->assertSee('Official')
            ->assertSee('Cooperative A');
    }

    public function test_an_already_expired_post_renders_as_expired_and_a_live_one_does_not(): void
    {
        $this->seedPost(['note' => 'stale sighting', 'expires_at' => now()->utc()->subHour()->format('Y-m-d H:i:s')]);
        $this->actAs('super_admin', null);

        $this->get(route('community-reports.index'))->assertOk()
            ->assertSee('stale sighting')
            ->assertSee('Expired')
            ->assertDontSee('Expires ');
    }

    public function test_a_live_post_renders_as_expiring_not_expired(): void
    {
        $this->seedPost(['note' => 'fresh sighting']);
        $this->actAs('super_admin', null);

        $this->get(route('community-reports.index'))->assertOk()
            ->assertSee('fresh sighting')
            ->assertSee('Expires ')
            ->assertDontSee('Expired');
    }

    public function test_org_admin_cannot_open_the_moderation_index(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('community-reports.index'))->assertForbidden();
    }

    public function test_org_admin_can_create_an_official_post_for_their_organization_only(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->post(route('community-reports.store'), [
            'report_type' => 'road_problem', 'vehicle_type' => 'bus', 'detail' => 'flood',
            'note' => 'Flooded at the bridge', 'latitude' => 12.5, 'longitude' => 124.3,
            // a forged tenant must be ignored
            'organization_id' => $this->orgB, 'is_official' => 0,
        ])->assertRedirect();

        $row = DB::table('community_reports')->first();
        $this->assertSame($this->orgA, $row->organization_id);
        $this->assertTrue((bool) $row->is_official);
        $this->assertSame('live', $row->status);
        $this->assertSame(1, DB::table('community_reports')->count());
    }

    public function test_an_official_post_gets_the_spec_lifetime_and_organization(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->post(route('community-reports.store'), [
            'report_type' => 'vehicle_at_terminal', 'vehicle_type' => 'van', 'detail' => 'many',
            'latitude' => 12.5, 'longitude' => 124.3,
        ])->assertRedirect();

        $row = DB::table('community_reports')->first();
        $observed = CarbonImmutable::parse($row->observed_at, 'UTC');
        $expires = CarbonImmutable::parse($row->expires_at, 'UTC');
        $this->assertSame(3600, (int) $observed->diffInSeconds($expires));
        $this->assertSame($this->orgA, $row->organization_id);
        $this->assertTrue((bool) $row->is_official);
        $this->assertSame('many', $row->detail);
    }

    public function test_an_official_post_with_a_bad_detail_is_refused(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->post(route('community-reports.store'), [
            'report_type' => 'vehicle_at_terminal', 'vehicle_type' => 'van', 'detail' => 'flood',
            'latitude' => 12.5, 'longitude' => 124.3,
        ])->assertSessionHasErrors('detail');
        $this->post(route('community-reports.store'), [
            'report_type' => 'vehicle_passed', 'vehicle_type' => 'van', 'detail' => 'many',
            'latitude' => 12.5, 'longitude' => 124.3,
        ])->assertSessionHasErrors('detail');
        $this->assertSame(0, DB::table('community_reports')->count());
    }

    public function test_super_admin_cannot_create_an_official_post(): void
    {
        $this->actAs('super_admin', null);

        $this->post(route('community-reports.store'), [
            'report_type' => 'long_wait', 'vehicle_type' => 'bus', 'latitude' => 12.5, 'longitude' => 124.3,
        ])->assertForbidden();
        $this->assertSame(0, DB::table('community_reports')->count());
    }

    public function test_org_admin_cannot_remove_another_organizations_official_post(): void
    {
        $theirs = $this->seedPost(['organization_id' => $this->orgB, 'is_official' => true]);
        $rider = $this->seedPost();
        $mine = $this->seedPost(['organization_id' => $this->orgA, 'is_official' => true]);
        $this->actAs('org_admin', $this->orgA);

        $this->delete(route('community-reports.destroy', $theirs))->assertNotFound();
        $this->delete(route('community-reports.destroy', $rider))->assertNotFound();
        $this->assertSame('live', $this->postStatus($theirs));
        $this->assertSame('live', $this->postStatus($rider));

        $this->delete(route('community-reports.destroy', $mine))->assertRedirect();
        $this->assertSame('removed', $this->postStatus($mine));
    }

    public function test_super_admin_can_remove_any_post(): void
    {
        $theirs = $this->seedPost(['organization_id' => $this->orgB, 'is_official' => true]);
        $rider = $this->seedPost();
        $this->actAs('super_admin', null);

        $this->delete(route('community-reports.destroy', $theirs))->assertRedirect();
        $this->delete(route('community-reports.destroy', $rider))->assertRedirect();
        $this->assertSame('removed', $this->postStatus($theirs));
        $this->assertSame('removed', $this->postStatus($rider));
    }

    public function test_blocking_an_account_requires_a_reason_and_hides_their_live_reports(): void
    {
        $a = $this->seedPost();
        $b = $this->seedPost();
        $removed = $this->seedPost(['status' => 'removed']);
        $other = $this->seedPost(['author_profile_id' => (string) Str::uuid()]);
        $this->actAs('super_admin', null);

        $this->post(route('community-reports.block', $a), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->assertNull(DB::table('profiles')->where('id', $this->authorId)->value('community_blocked_at'));
        $this->assertSame('live', $this->postStatus($a));

        $this->post(route('community-reports.block', $a), ['reason' => 'spam'])->assertRedirect();
        $this->assertNotNull(DB::table('profiles')->where('id', $this->authorId)->value('community_blocked_at'));
        $this->assertSame('spam', DB::table('profiles')->where('id', $this->authorId)->value('community_block_reason'));
        $this->assertSame('hidden', $this->postStatus($a));
        $this->assertSame('hidden', $this->postStatus($b));
        $this->assertSame('removed', $this->postStatus($removed));
        $this->assertSame('live', $this->postStatus($other));
    }

    public function test_blocking_is_super_admin_only_and_not_for_a_deleted_or_official_author(): void
    {
        $a = $this->seedPost();
        $gone = $this->seedPost(['author_profile_id' => null]);
        $official = $this->seedPost(['organization_id' => $this->orgA, 'is_official' => true]);

        $this->actAs('org_admin', $this->orgA);
        $this->post(route('community-reports.block', $a), ['reason' => 'spam'])->assertForbidden();

        $this->actAs('super_admin', null);
        $this->post(route('community-reports.block', $gone), ['reason' => 'spam'])->assertSessionHasErrors();
        $this->post(route('community-reports.block', $official), ['reason' => 'spam'])->assertSessionHasErrors();
        $this->assertNull(DB::table('profiles')->where('id', $this->authorId)->value('community_blocked_at'));
    }

    public function test_unblocking_does_not_unhide(): void
    {
        $a = $this->seedPost();
        $this->actAs('super_admin', null);
        $this->post(route('community-reports.block', $a), ['reason' => 'spam'])->assertRedirect();

        $this->post(route('community-reports.unblock', $a))->assertRedirect();
        $this->assertNull(DB::table('profiles')->where('id', $this->authorId)->value('community_blocked_at'));
        $this->assertNull(DB::table('profiles')->where('id', $this->authorId)->value('community_block_reason'));
        $this->assertSame('hidden', $this->postStatus($a));
    }

    public function test_clear_flags_is_super_admin_only_and_never_unremoves(): void
    {
        $flaggedHidden = $this->seedPost(['status' => 'hidden']);
        $this->flag($flaggedHidden, 5);
        $removed = $this->seedPost(['status' => 'removed']);
        $this->flag($removed, 2);
        $voteHidden = $this->seedPost(['status' => 'hidden']);
        $this->flag($voteHidden, 5);
        for ($i = 0; $i < 3; $i++) {
            DB::table('community_report_votes')->insert(['report_id' => $voteHidden, 'voter_profile_id' => (string) Str::uuid(), 'vote' => 'not_true']);
        }
        $official = $this->seedPost(['organization_id' => $this->orgA, 'is_official' => true]);
        $this->flag($official, 1);

        $this->actAs('org_admin', $this->orgA);
        $this->post(route('community-reports.clear-flags', $official))->assertForbidden();
        $this->assertSame(1, DB::table('community_report_flags')->where('report_id', $official)->count());

        $this->actAs('super_admin', null);
        $this->post(route('community-reports.clear-flags', $flaggedHidden))->assertRedirect();
        $this->assertSame('live', $this->postStatus($flaggedHidden));
        $this->assertSame(0, DB::table('community_report_flags')->where('report_id', $flaggedHidden)->count());

        $this->post(route('community-reports.clear-flags', $removed))->assertRedirect();
        $this->assertSame('removed', $this->postStatus($removed));
        $this->assertSame(0, DB::table('community_report_flags')->where('report_id', $removed)->count());

        // hidden by votes as well as flags: the flags go, the post stays hidden
        $this->post(route('community-reports.clear-flags', $voteHidden))->assertRedirect();
        $this->assertSame('hidden', $this->postStatus($voteHidden));
    }

    public function test_clear_flags_leaves_a_block_hidden_post_hidden(): void
    {
        $a = $this->seedPost();
        $this->flag($a, 5);
        $this->actAs('super_admin', null);
        $this->post(route('community-reports.block', $a), ['reason' => 'spam'])->assertRedirect();

        $this->post(route('community-reports.clear-flags', $a))->assertRedirect();
        $this->assertSame('hidden', $this->postStatus($a));
    }

    public function test_the_page_never_shows_an_author_name_or_email(): void
    {
        $id = $this->seedPost(['note' => 'visible note']);
        $this->flag($id, 1);
        $this->actAs('super_admin', null);

        $this->get(route('community-reports.index'))->assertOk()
            ->assertSee('visible note')
            ->assertDontSee('Secret Rider')
            ->assertDontSee('secret.rider@example.test')
            ->assertDontSee($this->authorId);

        $model = CommunityReport::query()->first();
        $this->assertArrayNotHasKey('author_profile_id', $model->toArray());
        $this->assertStringNotContainsString($this->authorId, $model->toJson());
    }

    public function test_the_rules_class_pins_lifetimes_and_details(): void
    {
        $o = CarbonImmutable::parse('2026-11-28 10:00:00', 'UTC');
        $this->assertSame('2026-11-28 11:00:00', CommunityReportRules::expiresAt('vehicle_at_terminal', $o)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 10:30:00', CommunityReportRules::expiresAt('vehicle_passed', $o)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 10:30:00', CommunityReportRules::expiresAt('long_wait', $o)->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 16:00:00', CommunityReportRules::expiresAt('road_problem', $o)->format('Y-m-d H:i:s'));
        // 'today' = the next Asia/Manila midnight (UTC+8): 10:00Z is 18:00 Manila, so 16:00Z.
        $this->assertSame('2026-11-28 16:00:00', CommunityReportRules::expiresAt('no_trips', $o, 'today')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-28 14:00:00', CommunityReportRules::expiresAt('no_trips', $o, 'until:2026-11-28T14:00:00Z')->format('Y-m-d H:i:s'));

        $this->assertTrue(CommunityReportRules::detailIsValid('vehicle_at_terminal', 'few'));
        $this->assertFalse(CommunityReportRules::detailIsValid('vehicle_at_terminal', null));
        $this->assertFalse(CommunityReportRules::detailIsValid('vehicle_passed', 'x'));
        $this->assertTrue(CommunityReportRules::detailIsValid('vehicle_passed', null));
        $this->assertTrue(CommunityReportRules::detailIsValid('road_problem', 'bridge_closed'));
        $this->assertFalse(CommunityReportRules::detailIsValid('road_problem', 'fire'));

        // clear_flags: back to live only if nothing else hides it
        $this->assertSame('live', CommunityReportRules::statusAfterClearFlags('hidden', false, false, 0, 0));
        $this->assertSame('hidden', CommunityReportRules::statusAfterClearFlags('hidden', false, true, 0, 0));
        $this->assertSame('hidden', CommunityReportRules::statusAfterClearFlags('hidden', false, false, 3, 0));
        $this->assertSame('live', CommunityReportRules::statusAfterClearFlags('hidden', true, false, 9, 0));
        $this->assertSame('removed', CommunityReportRules::statusAfterClearFlags('removed', false, false, 0, 0));
        $this->assertSame('live', CommunityReportRules::statusAfterClearFlags('live', false, false, 0, 0));
    }
}
