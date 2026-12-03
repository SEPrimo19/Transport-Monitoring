<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\TwoCooperativeFixture;
use Tests\TestCase;

/** OpenStreetMap place suggestions and the copy to the reverse route. */
class RoutePlaceSuggestTest extends TestCase
{
    use TwoCooperativeFixture;

    private string $routeA;

    private string $routeRev;

    private string $termA;

    private string $termB;

    private const LINE = [[12.0, 124.0], [12.1, 124.0], [12.2, 124.0]];

    private const REV = [[12.2, 124.0], [12.1, 124.0], [12.0, 124.0]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();
        Cache::flush();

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
        $this->routeA = $this->route($this->orgA, 'A-1', $this->termA, $this->termB);
        $this->routeRev = $this->route($this->orgA, 'A-2', $this->termB, $this->termA);
        $this->geometry($this->routeA, self::LINE);
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
        parent::tearDown();
    }

    private function route(string $org, string $code, string $from, string $to): string
    {
        $id = (string) Str::uuid();
        DB::table('routes')->insert(['id' => $id, 'organization_id' => $org, 'code' => $code, 'name' => $code, 'distance_km' => 22.24,
            'origin_terminal_id' => $from, 'destination_terminal_id' => $to]);

        return $id;
    }

    private function geometry(string $route, array $points): void
    {
        DB::table('route_geometry')->insert(['route_id' => $route, 'points' => json_encode($points), 'point_count' => count($points)]);
    }

    private function place(string $route, string $name, int $m, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('route_places')->insert($extra + [
            'id' => $id, 'route_id' => $route, 'organization_id' => $this->orgA, 'name' => $name, 'distance_m' => $m,
            'latitude' => 12.0, 'longitude' => 124.0,
        ]);

        return $id;
    }

    /** One Overpass response: node id, name, lat, lng, place type. */
    private function overpass(array $nodes): array
    {
        return ['elements' => array_map(fn ($n) => [
            'type' => 'node', 'id' => $n[0], 'lat' => $n[2], 'lon' => $n[3],
            'tags' => ['name' => $n[1], 'place' => $n[4] ?? 'village'],
        ], $nodes)];
    }

    public function test_suggest_lists_nearby_places_with_distance_and_filters_the_rest(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->place($this->routeA, 'Already Here', 5000);
        Http::fake(['*' => Http::response($this->overpass([
            [1, 'Barangay Uno', 12.1, 124.001],        // ~110 m off the line, mid-route
            [2, 'Too Far', 12.1, 124.05],              // ~5.4 km off the line
            [3, 'already here', 12.05, 124.0],         // same name as an existing place
            [4, 'Barangay Uno', 12.15, 124.003],       // duplicate name: closer one kept
            [5, 'By The Terminal', 12.0005, 124.0],    // within 150 m of the origin terminal
        ]))]);
        $this->post(route('places.terminals', $this->routeA));

        $this->post(route('places.suggest', $this->routeA))->assertOk()
            ->assertSee('Barangay Uno')
            ->assertSee('11.12 km')
            ->assertDontSee('Too Far')
            ->assertDontSee('By The Terminal')
            ->assertDontSee('value="3"', false);
        $this->assertSame(0, DB::table('route_places')->where('source', 'osm')->count(), 'nothing is saved by previewing');
    }

    public function test_import_saves_only_the_ticked_ones_as_osm(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Http::fake(['*' => Http::response($this->overpass([
            [1, 'Barangay Uno', 12.1, 124.001],
            [2, 'Barangay Dos', 12.15, 124.001],
        ]))]);

        $this->post(route('places.import', $this->routeA), ['pick' => ['2']])
            ->assertRedirect(route('places.index', $this->routeA));

        $rows = DB::table('route_places')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Barangay Dos', $rows[0]->name);
        $this->assertSame('osm', $rows[0]->source);
        $this->assertSame('place', $rows[0]->kind);
        $this->assertSame($this->orgA, $rows[0]->organization_id);
        $this->assertEqualsWithDelta(16679, (int) $rows[0]->distance_m, 20);
    }

    public function test_import_without_a_selection_changes_nothing(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Http::fake(['*' => Http::response($this->overpass([[1, 'Barangay Uno', 12.1, 124.001]]))]);

        $this->post(route('places.import', $this->routeA), [])->assertRedirect()->assertSessionHas('error');
        $this->assertSame(0, DB::table('route_places')->count());
    }

    public function test_overpass_failure_shows_a_clear_message_and_saves_nothing(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Http::fake(['*' => Http::response('busy', 504)]);

        $this->post(route('places.suggest', $this->routeA))
            ->assertRedirect(route('places.index', $this->routeA))
            ->assertSessionHas('error');
        $this->assertSame(0, DB::table('route_places')->count());
    }

    public function test_second_suggest_is_served_from_the_cache(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Http::fake(['*' => Http::response($this->overpass([[1, 'Barangay Uno', 12.1, 124.001]]))]);

        $this->post(route('places.suggest', $this->routeA))->assertOk();
        $this->post(route('places.suggest', $this->routeA))->assertOk();
        Http::assertSentCount(1);
    }

    public function test_suggest_needs_a_polyline_and_is_tenant_scoped(): void
    {
        $this->actAs('org_admin', $this->orgA);
        Http::fake();
        $noLine = $this->route($this->orgA, 'A-3', $this->termA, $this->termB);
        $this->post(route('places.suggest', $noLine))->assertRedirect()->assertSessionHas('error');

        $foreign = $this->route($this->orgB, 'B-1', $this->termA, $this->termB);
        $this->post(route('places.suggest', $foreign))->assertNotFound();
        $this->post(route('places.import', $foreign), ['pick' => ['1']])->assertNotFound();
        $this->post(route('places.reverse', $foreign))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_copy_to_reverse_flips_distances_orders_and_pins_terminals(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->geometry($this->routeRev, self::REV);
        $this->place($this->routeA, 'Allen Terminal', 0, ['kind' => 'terminal']);
        $this->place($this->routeA, 'Near Start', 2000, ['latitude' => 12.018, 'longitude' => 124.0, 'source' => 'osm']);
        $this->place($this->routeA, 'Near End', 20000, ['latitude' => 12.18, 'longitude' => 124.0, 'is_hidden' => true]);
        $this->place($this->routeA, 'Calbayog Terminal', 22239, ['kind' => 'terminal', 'latitude' => 12.2]);

        $this->post(route('places.reverse', $this->routeA))->assertRedirect(route('places.index', $this->routeRev));

        $rev = DB::table('route_places')->where('route_id', $this->routeRev)->orderBy('distance_m')->get()->keyBy('name');
        $this->assertSame(['Calbayog Terminal', 'Near End', 'Near Start', 'Allen Terminal'], $rev->keys()->all());
        $this->assertSame(0, (int) $rev['Calbayog Terminal']->distance_m);
        $this->assertEqualsWithDelta(2239, (int) $rev['Near End']->distance_m, 20);
        $this->assertEqualsWithDelta(20239, (int) $rev['Near Start']->distance_m, 20);
        $this->assertSame(22239, (int) $rev['Allen Terminal']->distance_m);
        $this->assertSame('terminal', $rev['Allen Terminal']->kind);
        $this->assertSame('osm', $rev['Near Start']->source);
        $this->assertTrue((bool) $rev['Near End']->is_hidden);
        $this->assertSame($this->orgA, $rev['Near Start']->organization_id);

        // Running it again adds nothing.
        $this->post(route('places.reverse', $this->routeA))->assertRedirect();
        $this->assertSame(4, DB::table('route_places')->where('route_id', $this->routeRev)->count());
    }

    public function test_copy_to_reverse_refuses_without_a_reverse_route_or_its_polyline(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->place($this->routeA, 'Near Start', 2000, ['latitude' => 12.018]);

        // Reverse exists but has no polyline.
        $this->post(route('places.reverse', $this->routeA))->assertRedirect(route('places.index', $this->routeA))->assertSessionHas('error');

        DB::table('routes')->where('id', $this->routeRev)->delete();
        $this->post(route('places.reverse', $this->routeA))->assertRedirect(route('places.index', $this->routeA))->assertSessionHas('error');
        $this->assertSame(1, DB::table('route_places')->count());
    }

    public function test_index_shows_the_new_buttons_only_with_a_polyline(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->get(route('places.index', $this->routeA))->assertOk()
            ->assertSee('Suggest places from OpenStreetMap')
            ->assertSee('Copy places to reverse route');
        $noLine = $this->route($this->orgA, 'A-3', $this->termA, $this->termB);
        $this->get(route('places.index', $noLine))->assertOk()->assertDontSee('Suggest places from OpenStreetMap');
    }

    public function test_places_page_has_a_click_map_with_the_polyline_and_places(): void
    {
        $this->actAs('org_admin', $this->orgA);
        $this->place($this->routeA, 'Barangay <Uno>', 5000, ['latitude' => 12.05]);

        $html = $this->get(route('places.index', $this->routeA))->assertOk()
            ->assertSee('id="place-map"', false)
            ->assertSee('id="place-lat"', false)
            ->getContent();
        $this->assertStringContainsString('data-polyline=',$html);
        $this->assertStringNotContainsString('Barangay <Uno>', $html, 'names in the map data are escaped, never raw');

        $noLine = $this->route($this->orgA, 'A-3', $this->termA, $this->termB);
        $this->get(route('places.index', $noLine))->assertOk()->assertDontSee('id="place-map"', false);
    }
}
