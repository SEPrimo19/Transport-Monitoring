<?php

namespace Tests\Feature;

use App\Support\RoutePlaceProjector;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\TwoCooperativeFixture;
use Tests\TestCase;

/** Route places and the distance projection, on a private in-memory SQLite database. */
class RoutePlaceTest extends TestCase
{
    use TwoCooperativeFixture;

    private string $routeA;

    private string $routeB;

    private string $termA;

    private string $termB;

    /** North-south line, 0.2 degrees of latitude (about 22,239 m) in two segments. */
    private const LINE = [[12.0, 124.0], [12.1, 124.0], [12.2, 124.0]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();

        Schema::create('fare_classes', fn (Blueprint $b) => $b->string('code')->primary());
        Schema::create('fare_schedules', fn (Blueprint $b) => $b->string('id')->primary());
        Schema::create('fare_fixed_fares', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('from_place_id')->nullable();
            $b->string('to_place_id')->nullable();
        });
        Schema::create('fare_reports', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('author_profile_id')->nullable();
            $b->string('route_id');
            $b->string('from_place_id');
            $b->string('to_place_id');
        });
        Schema::create('route_places', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('route_id');
            $b->string('organization_id');
            $b->string('name');
            $b->string('psgc_code')->nullable();
            $b->double('latitude')->default(0);
            $b->double('longitude')->default(0);
            $b->integer('distance_m')->default(0);
            $b->string('kind')->default('place');
            $b->boolean('is_hidden')->default(false);
            $b->string('source')->default('admin');
            $b->string('created_at')->nullable();
        });
        Schema::create('route_geometry', function (Blueprint $b) {
            $b->string('route_id')->primary();
            $b->string('organization_id')->nullable();
            $b->text('points');
            $b->integer('point_count');
            $b->string('source')->nullable();
        });
        Schema::create('terminals', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('organization_id')->nullable();
            $b->string('code')->nullable();
            $b->string('name');
            $b->double('latitude')->nullable();
            $b->double('longitude')->nullable();
            $b->boolean('is_active')->default(true);
        });
        Schema::table('routes', function (Blueprint $b) {
            $b->string('origin_terminal_id')->nullable();
            $b->string('destination_terminal_id')->nullable();
        });

        $this->termA = (string) Str::uuid();
        $this->termB = (string) Str::uuid();
        DB::table('terminals')->insert([
            ['id' => $this->termA, 'organization_id' => $this->orgA, 'code' => 'ALN', 'name' => 'Allen Terminal', 'latitude' => 12.0, 'longitude' => 124.0],
            ['id' => $this->termB, 'organization_id' => $this->orgA, 'code' => 'CAL', 'name' => 'Calbayog Terminal', 'latitude' => 12.2, 'longitude' => 124.0],
        ]);
        $this->routeA = $this->route($this->orgA, 'A-1', 22.24);
        $this->routeB = $this->route($this->orgB, 'B-1', 22.24);
        DB::table('routes')->where('id', $this->routeA)->update(['origin_terminal_id' => $this->termA, 'destination_terminal_id' => $this->termB]);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
        parent::tearDown();
    }

    private function route(string $org, string $code, float $km): string
    {
        $id = (string) Str::uuid();
        DB::table('routes')->insert(['id' => $id, 'organization_id' => $org, 'code' => $code, 'name' => $code, 'distance_km' => $km]);

        return $id;
    }

    private function geometry(string $route, array $points = self::LINE): void
    {
        DB::table('route_geometry')->insert(['route_id' => $route, 'points' => json_encode($points), 'point_count' => count($points)]);
    }

    private function place(string $org, string $route, string $name, int $m, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('route_places')->insert($extra + [
            'id' => $id, 'route_id' => $route, 'organization_id' => $org, 'name' => $name, 'distance_m' => $m,
            'latitude' => 12.0, 'longitude' => 124.0,
        ]);

        return $id;
    }

    // ---- projector (pure) ----

    public function test_point_on_first_vertex_is_zero(): void
    {
        $this->assertSame(0, (new RoutePlaceProjector)->distanceAlong(self::LINE, 12.0, 124.0));
    }

    public function test_point_beside_the_middle_is_about_half(): void
    {
        $p = new RoutePlaceProjector;
        $len = $p->lengthMetres(self::LINE);
        $d = $p->distanceAlong(self::LINE, 12.1, 124.002);
        $this->assertEqualsWithDelta($len / 2, $d, $len * 0.002);
    }

    public function test_points_beyond_the_ends_clamp(): void
    {
        $p = new RoutePlaceProjector;
        $this->assertSame($p->lengthMetres(self::LINE), $p->distanceAlong(self::LINE, 12.5, 124.0));
        $this->assertSame(0, $p->distanceAlong(self::LINE, 11.5, 124.0));
    }

    public function test_lat_lng_order_is_respected(): void
    {
        $p = new RoutePlaceProjector;
        $this->assertEqualsWithDelta(11119, $p->lengthMetres([[12.0, 124.0], [12.1, 124.0]]), 15);
        // Along longitude at 12 degrees north a 0.1 degree step is shorter (cos 12 = 0.978).
        $this->assertEqualsWithDelta(10878, $p->lengthMetres([[12.0, 124.0], [12.0, 124.1]]), 15);
        $this->assertEqualsWithDelta(5560, $p->distanceAlong([[12.0, 124.0], [12.1, 124.0]], 12.05, 124.0), 10);
    }

    public function test_equidistant_segments_pick_the_first_deterministically(): void
    {
        $out = [[12.0, 124.0], [12.1, 124.0], [12.0, 124.0]];
        $p = new RoutePlaceProjector;
        $a = $p->distanceAlong($out, 12.05, 124.001);
        $this->assertSame($a, $p->distanceAlong($out, 12.05, 124.001));
        $this->assertEqualsWithDelta(5560, $a, 10);
    }

    public function test_length_of_a_known_line(): void
    {
        $this->assertEqualsWithDelta(11119, (new RoutePlaceProjector)->lengthMetres([[12.0, 124.0], [12.1, 124.0]]), 10);
        $this->assertSame(0, (new RoutePlaceProjector)->lengthMetres([[12.0, 124.0]]));
    }

    // ---- recompute ----

    public function test_recompute_updates_places_and_pins_terminals(): void
    {
        $this->geometry($this->routeA);
        $len = (new RoutePlaceProjector)->lengthMetres(self::LINE);
        $a = $this->place($this->orgA, $this->routeA, 'Allen Terminal', 999, ['kind' => 'terminal', 'latitude' => 12.0]);
        $z = $this->place($this->orgA, $this->routeA, 'Calbayog Terminal', 5, ['kind' => 'terminal', 'latitude' => 12.2]);
        $m = $this->place($this->orgA, $this->routeA, 'Middle', 1, ['latitude' => 12.1, 'longitude' => 124.0]);
        $other = $this->place($this->orgB, $this->routeB, 'Other', 77);

        $n = (new RoutePlaceProjector)->recomputeRoute($this->routeA);

        $this->assertSame(3, $n);
        $this->assertSame(0, (int) DB::table('route_places')->where('id', $a)->value('distance_m'));
        $this->assertSame($len, (int) DB::table('route_places')->where('id', $z)->value('distance_m'));
        $this->assertEqualsWithDelta($len / 2, (int) DB::table('route_places')->where('id', $m)->value('distance_m'), 2);
        $this->assertSame(77, (int) DB::table('route_places')->where('id', $other)->value('distance_m'));
    }

    public function test_recompute_without_polyline_changes_nothing(): void
    {
        $m = $this->place($this->orgA, $this->routeA, 'Middle', 321);

        $this->assertSame(0, (new RoutePlaceProjector)->recomputeRoute($this->routeA));
        $this->assertSame(321, (int) DB::table('route_places')->where('id', $m)->value('distance_m'));
    }

    // ---- polyline save hook ----

    private function savePolyline(): \Illuminate\Testing\TestResponse
    {
        return $this->put(route('routes.geometry.update', $this->routeA), ['points' => json_encode(self::LINE)]);
    }

    public function test_polyline_save_triggers_the_recompute(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $m = $this->place($this->orgA, $this->routeA, 'Middle', 1, ['latitude' => 12.1, 'longitude' => 124.0]);

        $this->savePolyline()->assertRedirect();

        $this->assertGreaterThan(10000, (int) DB::table('route_places')->where('id', $m)->value('distance_m'));
    }

    public function test_recompute_failure_never_breaks_the_polyline_save(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->app->instance(RoutePlaceProjector::class, new class extends RoutePlaceProjector
        {
            public function recomputeRoute(string $routeId): int
            {
                throw new \RuntimeException('boom');
            }
        });

        $this->savePolyline()->assertRedirect()->assertSessionHas('status');
        $this->assertSame(1, DB::table('route_geometry')->where('route_id', $this->routeA)->count());
    }

    public function test_polyline_save_works_when_fare_tables_are_missing(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Schema::drop('route_places');

        $this->savePolyline()->assertRedirect()->assertSessionHas('status');
        $this->assertSame(1, DB::table('route_geometry')->where('route_id', $this->routeA)->count());
    }

    // ---- pages ----

    public function test_org_admin_lists_only_own_routes_places_in_distance_order(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->place($this->orgA, $this->routeA, 'Far place', 9000);
        $this->place($this->orgA, $this->routeA, 'Near place', 1000);
        $this->place($this->orgB, $this->routeB, 'Foreign place', 1);

        $this->get(route('places.index', $this->routeA))->assertOk()
            ->assertSeeInOrder(['Near place', 'Far place'])
            ->assertSee('1.00 km')
            ->assertDontSee('Foreign place');
        $this->get(route('places.index', $this->routeB))->assertNotFound();
    }

    public function test_cross_tenant_writes_are_404(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->geometry($this->routeB);
        $theirs = $this->place($this->orgB, $this->routeB, 'Theirs', 5);
        $mine = $this->place($this->orgA, $this->routeA, 'Mine', 5);

        $this->post(route('places.store', $this->routeB), ['name' => 'X', 'latitude' => 12.1, 'longitude' => 124])->assertNotFound();
        $this->put(route('places.update', [$this->routeB, $theirs]), ['name' => 'Hacked'])->assertNotFound();
        $this->post(route('places.visibility', [$this->routeB, $theirs]))->assertNotFound();
        $this->delete(route('places.destroy', [$this->routeB, $theirs]))->assertNotFound();
        $this->post(route('places.recompute', $this->routeB))->assertNotFound();
        $this->post(route('places.terminals', $this->routeB))->assertNotFound();
        // A foreign place addressed through my own route is not found either.
        $this->put(route('places.update', [$this->routeA, $theirs]), ['name' => 'Hacked'])->assertNotFound();
        $this->assertSame('Theirs', DB::table('route_places')->where('id', $theirs)->value('name'));
        $this->assertSame('Mine', DB::table('route_places')->where('id', $mine)->value('name'));
    }

    public function test_super_admin_cannot_reach_the_places_pages(): void
    {
        $this->actAs('super_admin', null);
        $this->get(route('places.index', $this->routeA))->assertForbidden();
    }

    public function test_add_a_place_computes_its_distance(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->geometry($this->routeA);

        $this->post(route('places.store', $this->routeA), ['name' => '  Barangay Uno ', 'latitude' => '12.1', 'longitude' => '124.001'])
            ->assertRedirect(route('places.index', $this->routeA));

        $row = DB::table('route_places')->first();
        $this->assertSame('Barangay Uno', $row->name);
        $this->assertSame($this->orgA, $row->organization_id);
        $this->assertSame('place', $row->kind);
        $this->assertSame('admin', $row->source);
        $this->assertEqualsWithDelta(11119, (int) $row->distance_m, 15);

        // Same name again (any case) is refused.
        $this->post(route('places.store', $this->routeA), ['name' => 'BARANGAY UNO', 'latitude' => '12.1', 'longitude' => '124'])
            ->assertSessionHasErrors('name');
        $this->assertSame(1, DB::table('route_places')->count());
    }

    public function test_add_is_refused_without_a_polyline(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->post(route('places.store', $this->routeA), ['name' => 'X', 'latitude' => '12.1', 'longitude' => '124'])
            ->assertSessionHasErrors('name');
        $this->assertSame(0, DB::table('route_places')->count());
    }

    public function test_rename_and_hide_show(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $id = $this->place($this->orgA, $this->routeA, 'Old', 5);

        $this->put(route('places.update', [$this->routeA, $id]), ['name' => 'New'])->assertRedirect();
        $this->assertSame('New', DB::table('route_places')->where('id', $id)->value('name'));

        $this->post(route('places.visibility', [$this->routeA, $id]))->assertRedirect();
        $this->assertEquals(1, DB::table('route_places')->where('id', $id)->value('is_hidden'));
        $this->post(route('places.visibility', [$this->routeA, $id]))->assertRedirect();
        $this->assertEquals(0, DB::table('route_places')->where('id', $id)->value('is_hidden'));
    }

    public function test_delete_is_refused_when_fare_reports_exist_without_reading_the_author(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $id = $this->place($this->orgA, $this->routeA, 'Reported', 5);
        $other = $this->place($this->orgA, $this->routeA, 'Other', 9);
        DB::table('fare_reports')->insert(['id' => (string) Str::uuid(), 'author_profile_id' => 'secret-author-1', 'route_id' => $this->routeA, 'from_place_id' => $other, 'to_place_id' => $id]);

        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $resp = $this->delete(route('places.destroy', [$this->routeA, $id]));

        $resp->assertRedirect();
        $this->assertStringContainsString('rider fare reports', (string) session('error'));
        $this->assertSame(1, DB::table('route_places')->where('id', $id)->count());
        $onReports = array_filter($sql, fn ($s) => stripos($s, 'fare_reports') !== false);
        $this->assertNotEmpty($onReports);
        foreach ($onReports as $s) {
            $this->assertStringNotContainsString('author_profile_id', $s);
            $this->assertDoesNotMatchRegularExpression('/select\s+\*/i', $s);
        }
    }

    public function test_delete_is_allowed_without_reports(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $id = $this->place($this->orgA, $this->routeA, 'Lonely', 5);

        $this->delete(route('places.destroy', [$this->routeA, $id]))->assertRedirect();
        $this->assertSame(0, DB::table('route_places')->where('id', $id)->count());
    }

    public function test_length_mismatch_warning_above_three_percent_only(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->geometry($this->routeA);
        $len = (new RoutePlaceProjector)->lengthMetres(self::LINE);

        DB::table('routes')->where('id', $this->routeA)->update(['distance_km' => $len / 1000 / 1.04]); // polyline 4% longer
        $this->get(route('places.index', $this->routeA))->assertOk()->assertSee('differs from the route distance');

        DB::table('routes')->where('id', $this->routeA)->update(['distance_km' => $len / 1000 / 1.02]); // 2%
        $this->get(route('places.index', $this->routeA))->assertOk()->assertDontSee('differs from the route distance');
    }

    public function test_ensure_terminals_creates_pins_and_is_idempotent(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->geometry($this->routeA);
        $len = (new RoutePlaceProjector)->lengthMetres(self::LINE);

        $this->post(route('places.terminals', $this->routeA))->assertRedirect();
        $this->post(route('places.terminals', $this->routeA))->assertRedirect();

        $rows = DB::table('route_places')->where('route_id', $this->routeA)->orderBy('distance_m')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['Allen Terminal', 'Calbayog Terminal'], $rows->pluck('name')->all());
        $this->assertSame([0, $len], $rows->pluck('distance_m')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['terminal', 'terminal'], $rows->pluck('kind')->all());
        $this->assertSame([$this->orgA], $rows->pluck('organization_id')->unique()->values()->all());
    }

    public function test_recompute_action_and_no_authors_on_pages(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->geometry($this->routeA);
        $id = $this->place($this->orgA, $this->routeA, 'Middle', 1, ['latitude' => 12.1]);
        DB::table('fare_reports')->insert(['id' => (string) Str::uuid(), 'author_profile_id' => 'secret-author-1', 'route_id' => $this->routeA, 'from_place_id' => $id, 'to_place_id' => $id]);

        $this->post(route('places.recompute', $this->routeA))->assertRedirect();
        $this->assertGreaterThan(10000, (int) DB::table('route_places')->where('id', $id)->value('distance_m'));
        $this->get(route('places.index', $this->routeA))->assertOk()->assertDontSee('secret-author-1');
    }

    public function test_place_names_are_escaped(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->place($this->orgA, $this->routeA, '<script>alert(1)</script>', 5);

        $this->get(route('places.index', $this->routeA))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_pages_degrade_when_fare_tables_are_missing(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Schema::drop('route_places');

        $this->get(route('places.index', $this->routeA))->assertOk()->assertSee('Fares are not set up yet');
    }

    public function test_routes_index_links_to_places(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->get(route('routes.index'))->assertOk()->assertSee(route('places.index', $this->routeA), false);
    }
}
