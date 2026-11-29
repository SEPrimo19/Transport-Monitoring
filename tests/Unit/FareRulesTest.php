<?php

namespace Tests\Unit;

use App\Support\FareRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The fare formula in exact decimals, pinned by the AMOEC poster values (migration 053's two schedules). */
class FareRulesTest extends TestCase
{
    private const NEW = ['base_km' => '4', 'base_fare' => '17.00', 'per_km' => '2.40', 'discount_percent' => '20', 'rounding_step' => '0.25'];

    private const OLD = ['base_km' => '4', 'base_fare' => '15.00', 'per_km' => '2.20', 'discount_percent' => '20', 'rounding_step' => '0.25'];

    public static function posterValues(): array
    {
        return [
            'new 4 km regular' => [self::NEW, '4', false, '17.00'],
            'new 5 km regular' => [self::NEW, '5', false, '19.50'],
            'new 10 km regular' => [self::NEW, '10', false, '31.50'],
            'new 50 km regular' => [self::NEW, '50', false, '127.50'],
            'new 4 km discounted' => [self::NEW, '4', true, '13.50'],
            'new 5 km discounted' => [self::NEW, '5', true, '15.50'],
            'new 10 km discounted' => [self::NEW, '10', true, '25.00'],
            'new 50 km discounted' => [self::NEW, '50', true, '102.00'],
            'old 5 km' => [self::OLD, '5', false, '17.25'],
            'old 10 km' => [self::OLD, '10', false, '28.25'],
            'old 25 km' => [self::OLD, '25', false, '61.25'],
            'old 50 km' => [self::OLD, '50', false, '116.25'],
            'new 73.5 km is charged as 74 km' => [self::NEW, '73.5', false, '185.00'],
            'under the base distance pays the base fare' => [self::NEW, '2', false, '17.00'],
        ];
    }

    #[DataProvider('posterValues')]
    public function test_the_formula_reproduces_the_poster_values(array $schedule, string $km, bool $discounted, string $expected): void
    {
        $this->assertSame($expected, FareRules::fare($schedule, $km, $discounted));
    }

    public function test_a_tie_rounds_up(): void
    {
        $schedule = ['base_km' => '4', 'base_fare' => '17.125', 'per_km' => '0', 'discount_percent' => '20', 'rounding_step' => '0.25'];
        $this->assertSame('17.25', FareRules::fare($schedule, '3', false));
    }

    public function test_distance_is_rounded_up_to_a_whole_km(): void
    {
        $this->assertSame('4', FareRules::wholeKmFromMetres(4000));
        $this->assertSame('5', FareRules::wholeKmFromMetres(4001));
        $this->assertSame('74', FareRules::wholeKm('73.5'));
        $this->assertSame('0', FareRules::wholeKmFromMetres(0));
    }

    public function test_overlap_rule(): void
    {
        $this->assertFalse(FareRules::rangesOverlap('2020-01-01', '2026-09-30', '2026-10-01', null));
        $this->assertTrue(FareRules::rangesOverlap('2020-01-01', '2026-10-01', '2026-10-01', null));
        $this->assertTrue(FareRules::rangesOverlap('2020-01-01', null, '2026-10-01', '2026-12-31'));
        $this->assertTrue(FareRules::rangesOverlap('2026-10-01', '2026-12-31', '2020-01-01', null));
    }

    public function test_amount_format_accepts_at_most_two_decimals(): void
    {
        $this->assertTrue(FareRules::isMoney('17'));
        $this->assertTrue(FareRules::isMoney('17.5'));
        $this->assertTrue(FareRules::isMoney('17.25'));
        $this->assertFalse(FareRules::isMoney('17.255'));
        $this->assertFalse(FareRules::isMoney('-1'));
        $this->assertFalse(FareRules::isMoney('abc'));
    }
}
