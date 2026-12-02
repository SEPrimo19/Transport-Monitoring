<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The community (ground) report rules, in one place so the tests pin them. They are the PHP twin of
 * migration 051 (post_community_report's lifetimes and detail checks, moderate_community_report's
 * clear_flags transition, set_community_block): this app reaches Postgres as the database owner
 * with Eloquent, so the auth.uid()-based RPCs cannot be called and the same rules are enforced here.
 */
final class CommunityReportRules
{
    public const TYPES = [
        'vehicle_at_terminal' => 'Vehicle at terminal',
        'vehicle_passed' => 'Vehicle passed',
        'long_wait' => 'Long wait',
        'no_trips' => 'No trips',
        'road_problem' => 'Road problem',
    ];

    public const VEHICLE_TYPES = ['bus' => 'Bus', 'van' => 'Van', 'jeepney' => 'Jeepney'];

    public const TERMINAL_DETAILS = ['many' => 'Many seats left', 'few' => 'Few seats left', 'full' => 'Full'];

    public const ROAD_DETAILS = [
        'flood' => 'Flood', 'landslide' => 'Landslide', 'bridge_closed' => 'Bridge closed',
        'accident' => 'Accident', 'other' => 'Other',
    ];

    public const NOTE_MAX = 140;

    public const BLOCK_REASON_MAX = 500;

    /** Posts per organization per rolling hour (official rate limit in post_community_report). */
    public const OFFICIAL_HOURLY_LIMIT = 30;

    /** A rider report is hidden when not_true - still_true reaches this many. */
    public const VOTE_HIDE_MARGIN = 3;

    /** Flags that hide a rider report pending review. */
    public const FLAG_HIDE_COUNT = 5;

    /** Minutes of life per type that has a fixed lifetime. */
    private const FIXED_MINUTES = [
        'vehicle_at_terminal' => 60,
        'vehicle_passed' => 30,
        'long_wait' => 30,
        'road_problem' => 360,
    ];

    /** The detail value a post of this type may carry: null = none allowed, array = one of these, string = free text rule. */
    public static function detailIsValid(string $type, ?string $detail): bool
    {
        $detail = $detail === null ? null : trim($detail);
        $detail = $detail === '' ? null : $detail;

        return match ($type) {
            'vehicle_at_terminal' => $detail !== null && array_key_exists($detail, self::TERMINAL_DETAILS),
            'road_problem' => $detail !== null && array_key_exists($detail, self::ROAD_DETAILS),
            'no_trips' => $detail === 'today' || ($detail !== null && str_starts_with($detail, 'until:')),
            'vehicle_passed', 'long_wait' => $detail === null,
            default => false,
        };
    }

    /**
     * When a post observed at $observed stops being true. no_trips: detail 'today' is the next
     * Asia/Manila midnight; 'until:<ISO-8601 with offset>' is that time, which must be after
     * $observed and at most 24 hours after it. Throws InvalidArgumentException otherwise.
     */
    public static function expiresAt(string $type, CarbonImmutable $observed, ?string $detail = null): CarbonImmutable
    {
        if (isset(self::FIXED_MINUTES[$type])) {
            return $observed->addMinutes(self::FIXED_MINUTES[$type]);
        }
        if ($type !== 'no_trips') {
            throw new InvalidArgumentException("Unknown report type {$type}");
        }
        if ($detail === 'today') {
            return $observed->setTimezone('Asia/Manila')->startOfDay()->addDay()->setTimezone('UTC');
        }
        if ($detail !== null && str_starts_with($detail, 'until:')) {
            $until = CarbonImmutable::parse(substr($detail, 6))->setTimezone('UTC')->startOfSecond();
            if ($until->lessThanOrEqualTo($observed) || $until->greaterThan($observed->addHours(24))) {
                throw new InvalidArgumentException('The "until" time must be after now and at most 24 hours ahead.');
            }

            return $until;
        }
        throw new InvalidArgumentException('No trips scope must be today or until:<time>.');
    }

    /** The no_trips detail for "for the next N hours" (1 to 24). */
    public static function noTripsUntil(CarbonImmutable $observed, int $hours): string
    {
        return 'until:'.$observed->addHours($hours)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * What clear_flags does to a report's status (never un-removes; returns a hidden report to live only
     * when nothing else keeps it hidden: the author is not blocked and, for a rider report, the votes
     * are not what hid it).
     */
    public static function statusAfterClearFlags(string $status, bool $isOfficial, bool $authorBlocked, int $notTrue, int $stillTrue): string
    {
        if ($status !== 'hidden') {
            return $status;
        }
        if (! $authorBlocked && ($isOfficial || $notTrue - $stillTrue < self::VOTE_HIDE_MARGIN)) {
            return 'live';
        }

        return 'hidden';
    }
}
