<?php

namespace App\Support;

/**
 * Validation facts and the fare formula for fare schedules, in EXACT decimals (bcmath on strings,
 * never floats). Mirrors migration 052's fare_typical_paid schedule computation:
 *
 *   km        = distance in metres / 1000, rounded UP to a whole km
 *   regular   = base_fare + per_km x (km - base_km)      (the second part only when km > base_km)
 *   discount  = both parts x (1 - discount_percent / 100)
 *   fare      = rounded ONCE at the end to the nearest rounding step, halves UP
 */
final class FareRules
{
    /** Internal working scale: exact for every product of two numeric(8,2)-sized values. */
    private const SCALE = 10;

    /** Upper bounds that mirror the migration's column sizes and CHECK constraints. */
    public const MAX_FARE = '5000';

    public const MAX_PER_KM = '1000';

    public const MAX_BASE_KM = '9999.99';

    public const MAX_STEP = '999.99';

    /** A money-style amount: digits with at most two decimals (no sign, no exponent). */
    public static function isMoney(string $value): bool
    {
        return preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value) === 1;
    }

    /** Whole km, rounded up, from a distance in metres ("4000" -> "4", "4001" -> "5"). */
    public static function wholeKmFromMetres(int $metres): string
    {
        $metres = max(0, $metres);

        return bcadd(bcdiv((string) ($metres + 999), '1000', 0), '0', 0);
    }

    /** Whole km, rounded up, from a decimal km string ("73.5" -> "74"). */
    public static function wholeKm(string $km): string
    {
        $floor = bcadd($km, '0', 0);

        return bccomp($km, $floor, self::SCALE) > 0 ? bcadd($floor, '1', 0) : $floor;
    }

    /**
     * The fare for one schedule at a distance, as a decimal string with two decimals.
     *
     * @param  array{base_km:string|int|float,base_fare:string|int|float,per_km:string|int|float,discount_percent:string|int|float,rounding_step:string|int|float}  $schedule
     */
    public static function fare(array $schedule, string|int $km, bool $discounted): string
    {
        $km = self::wholeKm((string) $km);
        $baseKm = self::dec($schedule['base_km']);
        $extra = bccomp($km, $baseKm, self::SCALE) > 0
            ? bcmul(self::dec($schedule['per_km']), bcsub($km, $baseKm, self::SCALE), self::SCALE)
            : '0';
        $total = bcadd(self::dec($schedule['base_fare']), $extra, self::SCALE);

        if ($discounted) {
            $factor = bcdiv(bcsub('100', self::dec($schedule['discount_percent']), self::SCALE), '100', self::SCALE);
            $total = bcmul($total, $factor, self::SCALE);
        }

        // Nearest step, halves up: floor(total / step + 0.5) x step.
        $step = self::dec($schedule['rounding_step']);
        $steps = bcadd(bcdiv($total, $step, self::SCALE), '0.5', self::SCALE);

        return bcmul(bcadd($steps, '0', 0), $step, 2);
    }

    /** Do two inclusive date ranges ('Y-m-d' strings, a null end meaning open ended) share a day? */
    public static function rangesOverlap(string $fromA, ?string $toA, string $fromB, ?string $toB): bool
    {
        return ($toA === null || $fromB <= $toA) && ($toB === null || $fromA <= $toB);
    }

    /** @return array<string, array<int, mixed>> validation rules shared by create and update; class codes injected */
    public static function scheduleRules(array $activeClassCodes): array
    {
        $money = fn (string $max, bool $positive) => [
            'required', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/',
            function (string $attribute, mixed $value, \Closure $fail) use ($max, $positive) {
                if (! is_string($value) || ! self::isMoney($value)) {
                    return;
                }
                if ($positive && bccomp($value, '0', 2) <= 0) {
                    $fail('The :attribute must be more than zero.');
                }
                if (bccomp($value, $max, 2) > 0) {
                    $fail('The :attribute may not be more than '.$max.'.');
                }
            },
        ];

        return [
            'fare_class' => ['required', 'string', \Illuminate\Validation\Rule::in($activeClassCodes)],
            'base_km' => $money(self::MAX_BASE_KM, true),
            'base_fare' => $money(self::MAX_FARE, true),
            'per_km' => $money(self::MAX_PER_KM, false),
            'discount_percent' => $money('100', false),
            'rounding_step' => $money(self::MAX_STEP, true),
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'source_note' => ['nullable', 'string', 'max:500'],
            'ltfrb_reference' => ['nullable', 'string', 'max:200'],
            'ltfrb_effective_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public static function fixedFareRules(array $activeClassCodes): array
    {
        $money = fn (bool $required) => [
            $required ? 'required' : 'nullable', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/',
            function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value) && self::isMoney($value)
                    && (bccomp($value, '0', 2) <= 0 || bccomp($value, self::MAX_FARE, 2) > 0)) {
                    $fail('The :attribute must be more than 0 and at most '.self::MAX_FARE.'.');
                }
            },
        ];

        return [
            'route_id' => ['required', 'uuid'],
            'from_place_id' => ['required', 'uuid'],
            'to_place_id' => ['required', 'uuid', 'different:from_place_id'],
            'fare_class' => ['required', 'string', \Illuminate\Validation\Rule::in($activeClassCodes)],
            'regular_fare' => $money(true),
            'discounted_fare' => $money(false),
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
        ];
    }

    /** A schedule's status for a day: 'upcoming', 'in force' or 'ended'. */
    public static function status(string $from, ?string $to, string $today): string
    {
        if ($from > $today) {
            return 'upcoming';
        }

        return ($to !== null && $to < $today) ? 'ended' : 'in force';
    }

    /** Normalises a number from the database or a form into a plain decimal string for bcmath. */
    private static function dec(string|int|float $value): string
    {
        $s = is_float($value) ? rtrim(rtrim(number_format($value, self::SCALE, '.', ''), '0'), '.') : (string) $value;

        return $s === '' ? '0' : $s;
    }
}
