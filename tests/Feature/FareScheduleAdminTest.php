<?php

namespace Tests\Feature;

use App\Models\FareSchedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\TwoCooperativeFixture;
use Tests\TestCase;

/**
 * Fare schedules, fixed fares and the vehicle fare class in the web admin, on a private in-memory
 * SQLite database (migration 052 is never applied by this suite).
 */
class FareScheduleAdminTest extends TestCase
{
    use TwoCooperativeFixture;

    private string $routeA;

    private string $routeB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFixture();

        Schema::create('fare_classes', function (Blueprint $b) {
            $b->string('code')->primary();
            $b->string('label');
            $b->boolean('is_active')->default(true);
        });
        Schema::create('fare_schedules', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('organization_id')->nullable();
            $b->string('fare_class');
            $b->decimal('base_km', 6, 2);
            $b->decimal('base_fare', 8, 2);
            $b->decimal('per_km', 8, 2);
            $b->decimal('discount_percent', 5, 2)->default(20);
            $b->decimal('rounding_step', 5, 2)->default(0.25);
            $b->string('effective_from');
            $b->string('effective_to')->nullable();
            $b->string('source_note')->nullable();
            $b->string('ltfrb_reference')->nullable();
            $b->string('ltfrb_effective_date')->nullable();
            $b->boolean('is_confirmed')->default(false);
            $b->string('created_at')->nullable();
        });
        Schema::create('route_places', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('route_id');
            $b->string('organization_id');
            $b->string('name');
            $b->integer('distance_m')->default(0);
            $b->boolean('is_hidden')->default(false);
        });
        Schema::create('fare_fixed_fares', function (Blueprint $b) {
            $b->string('id')->primary();
            $b->string('organization_id');
            $b->string('route_id');
            $b->string('from_place_id');
            $b->string('to_place_id');
            $b->string('fare_class');
            $b->decimal('regular_fare', 8, 2);
            $b->decimal('discounted_fare', 8, 2)->nullable();
            $b->string('effective_from');
            $b->string('effective_to')->nullable();
        });
        Schema::table('vehicles', function (Blueprint $b) {
            $b->integer('capacity_total')->nullable();
            $b->boolean('has_front_seats')->default(true);
            $b->string('fare_class')->nullable();
            $b->string('created_at')->nullable();
            $b->string('updated_at')->nullable();
        });
        DB::table('fare_classes')->insert([
            ['code' => 'modern_puj', 'label' => 'Modern PUJ', 'is_active' => true],
            ['code' => 'ordinary_bus', 'label' => 'Ordinary bus', 'is_active' => true],
            ['code' => 'retired_class', 'label' => 'Retired class', 'is_active' => false],
        ]);
        $this->routeA = $this->seedRoute($this->orgA, 'A-1');
        $this->routeB = $this->seedRoute($this->orgB, 'B-1');
    }

    protected function tearDown(): void
    {
        $this->tearDownFixture();
        parent::tearDown();
    }

    private function seedSchedule(?string $org, array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('fare_schedules')->insert($extra + [
            'id' => $id, 'organization_id' => $org, 'fare_class' => 'modern_puj', 'base_km' => 4, 'base_fare' => 17.00,
            'per_km' => 2.40, 'discount_percent' => 20, 'rounding_step' => 0.25,
            'effective_from' => '2026-10-01', 'effective_to' => null, 'is_confirmed' => $org !== null,
            'source_note' => 'poster',
        ]);

        return $id;
    }

    private function place(string $org, string $route, string $name, int $m, bool $hidden = false): string
    {
        $id = (string) Str::uuid();
        DB::table('route_places')->insert(['id' => $id, 'route_id' => $route, 'organization_id' => $org, 'name' => $name, 'distance_m' => $m, 'is_hidden' => $hidden]);

        return $id;
    }

    private function scheduleInput(array $over = []): array
    {
        return $over + [
            'fare_class' => 'ordinary_bus', 'base_km' => '5', 'base_fare' => '20.00', 'per_km' => '2.50',
            'discount_percent' => '20', 'rounding_step' => '0.25', 'effective_from' => '2027-01-01',
            'source_note' => 'poster',
        ];
    }

    public function test_org_admin_lists_only_their_organizations_schedules(): void
    {
        $this->seedSchedule($this->orgA, ['source_note' => 'ours']);
        $this->seedSchedule($this->orgB, ['source_note' => 'theirs-secret']);
        $this->seedSchedule(null, ['source_note' => 'reference-note']);
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('fares.index'))->assertOk()
            ->assertSee('ours')
            ->assertDontSee('theirs-secret')
            ->assertDontSee('reference-note');
    }

    public function test_org_admin_cannot_edit_another_organizations_schedule(): void
    {
        $theirs = $this->seedSchedule($this->orgB);
        $reference = $this->seedSchedule(null);
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('fares.edit', $theirs))->assertNotFound();
        $this->put(route('fares.update', $theirs), $this->scheduleInput())->assertNotFound();
        $this->post(route('fares.end', $theirs))->assertNotFound();
        $this->get(route('fares.edit', $reference))->assertNotFound();
    }

    public function test_org_admin_cannot_create_a_reference_schedule(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('platform-fares.create'))->assertForbidden();
        $this->post(route('platform-fares.store'), $this->scheduleInput())->assertForbidden();
        $this->assertSame(0, DB::table('fare_schedules')->count());

        // A forged blank organization on the org route still lands in their own organization.
        $this->post(route('fares.store'), $this->scheduleInput(['organization_id' => '']));
        $this->assertSame(0, DB::table('fare_schedules')->whereNull('organization_id')->count());
    }

    public function test_org_admin_schedule_is_confirmed_by_default_and_organization_comes_from_the_session(): void
    {
        $this->actAs('org_admin', $this->orgA);

        $this->post(route('fares.store'), $this->scheduleInput(['organization_id' => $this->orgB, 'is_confirmed' => '0']))
            ->assertRedirect(route('fares.index'));

        $row = DB::table('fare_schedules')->first();
        $this->assertSame($this->orgA, $row->organization_id);
        $this->assertEquals(1, $row->is_confirmed);
    }

    public function test_super_admin_can_create_a_reference_schedule_and_it_is_never_confirmed(): void
    {
        $this->actAs('super_admin', null);

        $this->post(route('platform-fares.store'), $this->scheduleInput(['organization_id' => '', 'is_confirmed' => '1']))
            ->assertRedirect(route('platform-fares.index'));

        $row = DB::table('fare_schedules')->first();
        $this->assertNull($row->organization_id);
        $this->assertEquals(0, $row->is_confirmed);
    }

    public function test_super_admin_can_create_on_behalf_of_an_organization_with_a_source_note(): void
    {
        $this->actAs('super_admin', null);

        $this->post(route('platform-fares.store'), $this->scheduleInput(['organization_id' => $this->orgB, 'is_confirmed' => '1', 'source_note' => 'Entered from the poster']))
            ->assertRedirect(route('platform-fares.index'));
        $row = DB::table('fare_schedules')->first();
        $this->assertSame($this->orgB, $row->organization_id);
        $this->assertEquals(1, $row->is_confirmed);

        // Without a source note, on behalf of an organization is refused.
        $this->post(route('platform-fares.store'), $this->scheduleInput(['organization_id' => $this->orgA, 'source_note' => '', 'effective_from' => '2030-01-01']))
            ->assertSessionHasErrors('source_note');
        $this->assertSame(1, DB::table('fare_schedules')->count());
    }

    public function test_super_admin_sees_every_organizations_schedules_with_names(): void
    {
        $this->seedSchedule($this->orgA);
        $this->seedSchedule($this->orgB, ['fare_class' => 'ordinary_bus']);
        $this->seedSchedule(null);
        $this->actAs('super_admin', null);

        $this->get(route('platform-fares.index'))->assertOk()
            ->assertSee('Cooperative A')->assertSee('Cooperative B')->assertSee('Reference');
        $this->get(route('fares.index'))->assertForbidden();
    }

    public function test_overlapping_schedules_for_the_same_organization_and_class_are_refused(): void
    {
        $this->seedSchedule($this->orgA, ['effective_from' => '2020-01-01', 'effective_to' => '2026-09-30']);
        $this->actAs('org_admin', $this->orgA);

        // Overlaps the old one by a day.
        $this->post(route('fares.store'), $this->scheduleInput(['fare_class' => 'modern_puj', 'effective_from' => '2026-09-30']))
            ->assertSessionHasErrors('effective_from');
        $this->assertSame(1, DB::table('fare_schedules')->count());

        // Adjacent (the day after) is fine, and so is another class.
        $this->post(route('fares.store'), $this->scheduleInput(['fare_class' => 'modern_puj', 'effective_from' => '2026-10-01']))
            ->assertSessionHasNoErrors();
        $this->post(route('fares.store'), $this->scheduleInput(['fare_class' => 'ordinary_bus', 'effective_from' => '2026-09-30']))
            ->assertSessionHasNoErrors();
        $this->assertSame(3, DB::table('fare_schedules')->count());

        // Editing a schedule into the previous one's range is refused; editing it in place is not.
        $new = DB::table('fare_schedules')->where('effective_from', '2026-10-01')->value('id');
        $this->put(route('fares.update', $new), $this->scheduleInput(['fare_class' => 'modern_puj', 'effective_from' => '2026-10-01']))
            ->assertSessionHasNoErrors();
        $this->put(route('fares.update', $new), $this->scheduleInput(['fare_class' => 'modern_puj', 'effective_from' => '2026-06-01']))
            ->assertSessionHasErrors('effective_from');
    }

    public function test_reference_schedules_overlap_only_among_reference_schedules(): void
    {
        $this->seedSchedule($this->orgA, ['effective_from' => '2027-01-01']);
        $this->seedSchedule(null, ['effective_from' => '2027-01-01']);
        $this->actAs('super_admin', null);

        // The same dates as the other reference schedule of that class: refused. Another class: fine.
        $this->post(route('platform-fares.store'), $this->scheduleInput(['organization_id' => '', 'fare_class' => 'modern_puj']))
            ->assertSessionHasErrors('effective_from');
        $this->post(route('platform-fares.store'), $this->scheduleInput(['organization_id' => '', 'fare_class' => 'ordinary_bus']))
            ->assertSessionHasNoErrors();
    }

    public function test_invalid_amounts_are_refused(): void
    {
        $this->actAs('org_admin', $this->orgA);
        foreach ([
            ['base_km' => '0'], ['base_fare' => '0'], ['base_fare' => '17.123'], ['per_km' => '-1'],
            ['discount_percent' => '101'], ['rounding_step' => '0'], ['fare_class' => 'retired_class'],
            ['fare_class' => 'no_such_class'], ['effective_to' => '2026-12-31', 'effective_from' => '2027-01-01'],
        ] as $bad) {
            $this->post(route('fares.store'), $this->scheduleInput($bad))->assertSessionHasErrors();
        }
        $this->assertSame(0, DB::table('fare_schedules')->count());
    }

    public function test_end_now_closes_an_in_force_schedule(): void
    {
        $id = $this->seedSchedule($this->orgA, ['effective_from' => '2020-01-01']);
        $this->actAs('org_admin', $this->orgA);

        $this->post(route('fares.end', $id))->assertRedirect(route('fares.index'));

        $today = now('Asia/Manila')->format('Y-m-d');
        $this->assertSame($today, DB::table('fare_schedules')->where('id', $id)->value('effective_to'));
    }

    public function test_a_fixed_fare_needs_two_different_places_of_the_same_route_and_organization(): void
    {
        $a1 = $this->place($this->orgA, $this->routeA, 'Alpha', 1000);
        $a2 = $this->place($this->orgA, $this->routeA, 'Beta', 5000);
        $aHidden = $this->place($this->orgA, $this->routeA, 'Ghost', 7000, true);
        $otherRoute = $this->seedRoute($this->orgA, 'A-2');
        $c1 = $this->place($this->orgA, $otherRoute, 'Gamma', 2000);
        $b1 = $this->place($this->orgB, $this->routeB, 'Theirs', 100);
        $this->actAs('org_admin', $this->orgA);

        $ok = ['route_id' => $this->routeA, 'from_place_id' => $a1, 'to_place_id' => $a2, 'fare_class' => 'modern_puj',
            'regular_fare' => '40.00', 'discounted_fare' => '32.00', 'effective_from' => '2026-10-01', 'effective_to' => '2026-12-31'];

        foreach ([
            ['to_place_id' => $a1],
            ['to_place_id' => $c1],
            ['to_place_id' => $aHidden],
            ['to_place_id' => $b1],
            ['route_id' => $this->routeB],
            ['regular_fare' => '0'], ['regular_fare' => '5000.01'], ['regular_fare' => '40.123'],
            ['discounted_fare' => '41.00'],
            ['fare_class' => 'retired_class'],
        ] as $bad) {
            $this->post(route('fares.fixed.store'), $bad + $ok)->assertSessionHasErrors();
        }
        $this->assertSame(0, DB::table('fare_fixed_fares')->count());

        $this->post(route('fares.fixed.store'), $ok)->assertSessionHasNoErrors()->assertRedirect(route('fares.index'));
        $row = DB::table('fare_fixed_fares')->first();
        $this->assertSame($this->orgA, $row->organization_id);

        // The same pair in the other direction, same class and start date, is a duplicate.
        $this->post(route('fares.fixed.store'), ['from_place_id' => $a2, 'to_place_id' => $a1] + $ok)->assertSessionHasErrors();
        $this->assertSame(1, DB::table('fare_fixed_fares')->count());

        // Regular fare required, discounted optional.
        $this->post(route('fares.fixed.store'), ['regular_fare' => '', 'effective_from' => '2027-01-01'] + $ok)->assertSessionHasErrors('regular_fare');
        $this->post(route('fares.fixed.store'), ['discounted_fare' => '', 'effective_from' => '2027-01-01', 'effective_to' => ''] + $ok)->assertSessionHasNoErrors();
    }

    public function test_overlapping_fixed_fares_for_the_same_pair_and_class_are_refused(): void
    {
        $a1 = $this->place($this->orgA, $this->routeA, 'Alpha', 1000);
        $a2 = $this->place($this->orgA, $this->routeA, 'Beta', 5000);
        $this->actAs('org_admin', $this->orgA);
        $base = ['route_id' => $this->routeA, 'from_place_id' => $a1, 'to_place_id' => $a2, 'fare_class' => 'modern_puj',
            'regular_fare' => '40.00', 'discounted_fare' => '', 'effective_from' => '2026-01-01', 'effective_to' => ''];

        // Open-ended old fare, then a new one from 1 December without ending the old one: refused.
        $this->post(route('fares.fixed.store'), $base)->assertSessionHasNoErrors();
        $this->post(route('fares.fixed.store'), ['effective_from' => '2026-12-01', 'regular_fare' => '45.00'] + $base)->assertSessionHasErrors('effective_from');
        $this->assertSame(1, DB::table('fare_fixed_fares')->count());

        // The reversed pair is the same pair.
        $this->post(route('fares.fixed.store'), ['from_place_id' => $a2, 'to_place_id' => $a1, 'effective_from' => '2026-12-01'] + $base)->assertSessionHasErrors('effective_from');
        $this->assertSame(1, DB::table('fare_fixed_fares')->count());

        // End the old one on 30 Nov: the new one starting 1 Dec is adjacent, not overlapping.
        $old = DB::table('fare_fixed_fares')->value('id');
        $this->put(route('fares.fixed.update', $old), ['effective_to' => '2026-11-30'] + $base)->assertSessionHasNoErrors();
        $this->post(route('fares.fixed.store'), ['effective_from' => '2026-12-01', 'regular_fare' => '45.00'] + $base)->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('fare_fixed_fares')->count());

        // Editing a row never overlaps itself.
        $this->put(route('fares.fixed.update', $old), ['effective_to' => '2026-11-30', 'regular_fare' => '41.00'] + $base)->assertSessionHasNoErrors();
        $this->assertEquals(41, DB::table('fare_fixed_fares')->where('id', $old)->value('regular_fare'));
    }

    public function test_super_admin_cannot_manage_fixed_fares_and_org_admin_cannot_touch_another_organizations(): void
    {
        $p1 = $this->place($this->orgB, $this->routeB, 'X', 0);
        $p2 = $this->place($this->orgB, $this->routeB, 'Y', 3000);
        $id = (string) Str::uuid();
        DB::table('fare_fixed_fares')->insert(['id' => $id, 'organization_id' => $this->orgB, 'route_id' => $this->routeB,
            'from_place_id' => $p1, 'to_place_id' => $p2, 'fare_class' => 'modern_puj', 'regular_fare' => 30, 'effective_from' => '2026-10-01']);

        $this->actAs('org_admin', $this->orgA);
        $this->get(route('fares.fixed.edit', $id))->assertNotFound();
        $this->delete(route('fares.fixed.destroy', $id))->assertNotFound();
        $this->assertSame(1, DB::table('fare_fixed_fares')->count());

        $this->actAs('super_admin', null);
        $this->post(route('fares.fixed.store'), [])->assertForbidden();
    }

    public function test_a_fixed_fare_can_be_edited_and_deleted_by_its_organization(): void
    {
        $p1 = $this->place($this->orgA, $this->routeA, 'X', 0);
        $p2 = $this->place($this->orgA, $this->routeA, 'Y', 3000);
        $id = (string) Str::uuid();
        DB::table('fare_fixed_fares')->insert(['id' => $id, 'organization_id' => $this->orgA, 'route_id' => $this->routeA,
            'from_place_id' => $p1, 'to_place_id' => $p2, 'fare_class' => 'modern_puj', 'regular_fare' => 30, 'effective_from' => '2026-10-01']);
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('fares.fixed.edit', $id))->assertOk();
        $this->put(route('fares.fixed.update', $id), ['route_id' => $this->routeA, 'from_place_id' => $p1, 'to_place_id' => $p2,
            'fare_class' => 'modern_puj', 'regular_fare' => '35.00', 'discounted_fare' => '', 'effective_from' => '2026-10-01'])
            ->assertSessionHasNoErrors();
        $this->assertEquals(35, DB::table('fare_fixed_fares')->where('id', $id)->value('regular_fare'));

        $this->delete(route('fares.fixed.destroy', $id))->assertRedirect(route('fares.index'));
        $this->assertSame(0, DB::table('fare_fixed_fares')->count());
    }

    public function test_the_vehicle_form_saves_fare_class_only_from_the_active_list(): void
    {
        $vehicle = (string) Str::uuid();
        DB::table('vehicles')->insert(['id' => $vehicle, 'organization_id' => $this->orgA, 'plate_number' => 'ABC-1234', 'status' => 'active', 'capacity_total' => 20]);
        $this->actAs('org_admin', $this->orgA);

        $base = ['plate_number' => 'ABC-1234', 'capacity_total' => 20, 'status' => 'active'];

        $this->get(route('vehicles.edit', $vehicle))->assertOk()
            ->assertSee('Modern PUJ')->assertSee('Ordinary bus')->assertDontSee('Retired class');

        $this->put(route('vehicles.update', $vehicle), $base + ['fare_class' => 'retired_class'])->assertSessionHasErrors('fare_class');
        $this->put(route('vehicles.update', $vehicle), $base + ['fare_class' => 'made_up'])->assertSessionHasErrors('fare_class');
        $this->assertNull(DB::table('vehicles')->where('id', $vehicle)->value('fare_class'));

        $this->put(route('vehicles.update', $vehicle), $base + ['fare_class' => 'modern_puj'])->assertSessionHasNoErrors();
        $this->assertSame('modern_puj', DB::table('vehicles')->where('id', $vehicle)->value('fare_class'));

        $this->put(route('vehicles.update', $vehicle), $base + ['fare_class' => ''])->assertSessionHasNoErrors();
        $this->assertNull(DB::table('vehicles')->where('id', $vehicle)->value('fare_class'));
    }

    public function test_the_preview_reproduces_the_poster_values(): void
    {
        $this->seedSchedule($this->orgA);
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('fares.index'))->assertOk()
            ->assertSee('19.50')->assertSee('15.50')
            ->assertSee('31.50')->assertSee('127.50');
    }

    public function test_the_pages_never_show_an_author_or_rider_data(): void
    {
        $this->seedSchedule($this->orgA);
        $riderId = (string) Str::uuid();
        DB::table('profiles')->insert(['id' => $riderId, 'full_name' => 'Secret Rider', 'role' => 'passenger', 'organization_id' => null]);
        $this->actAs('org_admin', $this->orgA);

        foreach ([route('fares.index'), route('fares.create'), route('fares.fixed.create')] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Secret Rider')->assertDontSee('author', false);
        }
        $this->assertFalse(Schema::hasTable('fare_reports'));
    }

    public function test_a_source_note_containing_markup_is_escaped(): void
    {
        $this->seedSchedule($this->orgA, ['source_note' => '<script>alert(1)</script>']);
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('fares.index'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;', false);
    }

    public function test_the_model_refuses_mass_assignment_and_casts_money_to_strings(): void
    {
        $id = $this->seedSchedule($this->orgA);
        $this->actAs('org_admin', $this->orgA);
        $s = FareSchedule::query()->findOrFail($id);
        $this->assertSame('17.00', $s->base_fare);
        $this->assertSame('2.40', $s->per_km);
        $this->assertSame(['*'], $s->getGuarded());
    }

    public function test_the_vehicle_admin_still_works_before_migration_052_is_applied(): void
    {
        Schema::drop('fare_classes');
        Schema::table('vehicles', fn (Blueprint $b) => $b->dropColumn('fare_class'));
        $vehicle = (string) Str::uuid();
        DB::table('vehicles')->insert(['id' => $vehicle, 'organization_id' => $this->orgA, 'plate_number' => 'ABC-1234', 'status' => 'active', 'capacity_total' => 20]);
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('vehicles.edit', $vehicle))->assertOk()->assertDontSee('Fare class');
        $this->get(route('vehicles.create'))->assertOk();
        $this->put(route('vehicles.update', $vehicle), ['plate_number' => 'ABC-1234', 'capacity_total' => 25, 'status' => 'active', 'fare_class' => 'modern_puj'])
            ->assertSessionHasNoErrors();
        $this->assertEquals(25, DB::table('vehicles')->where('id', $vehicle)->value('capacity_total'));
    }

    public function test_the_fares_pages_say_fares_are_not_set_up_yet_when_the_tables_are_missing(): void
    {
        Schema::drop('fare_classes');
        Schema::drop('fare_schedules');
        Schema::drop('fare_fixed_fares');
        $this->actAs('org_admin', $this->orgA);

        $this->get(route('fares.index'))->assertOk()->assertSee('Fares are not set up yet');
        $this->actAs('super_admin', null);
        $this->get(route('platform-fares.index'))->assertOk()->assertSee('Fares are not set up yet');
    }
}
