<?php

namespace App\Models;

use App\Support\AdminContext;
use App\Support\FareRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps public.fare_schedules (migration 052). organization_id NULL is the REFERENCE scope (an
 * LTFRB-based estimate, super admin only, never confirmed).
 *
 * NOT using BelongsToOrganization on purpose: its global scope would hide the reference rows from
 * everyone but a super admin and its creating hook would stamp or refuse a null organization. Scoping
 * is explicit instead: every read goes through visibleTo(), every write is built by the controller
 * with forceFill (mass assignment is closed) from the session, never from request input.
 */
class FareSchedule extends Model
{
    use HasUuids;

    protected $table = 'fare_schedules';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = [
        'base_km' => 'decimal:2',
        'base_fare' => 'decimal:2',
        'per_km' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'rounding_step' => 'decimal:2',
        'is_confirmed' => 'boolean',
    ];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** Org admin: their own organization's rows only (reference rows excluded). Super admin: everything. */
    public function scopeVisibleTo(Builder $query, AdminContext $ctx): Builder
    {
        if ($ctx->isSuperAdmin()) {
            return $query;
        }

        return $ctx->organizationId !== null
            ? $query->where($this->getTable().'.organization_id', $ctx->organizationId)
            : $query->whereRaw('1 = 0');
    }

    /** 'Y-m-d' of a date attribute, which the raw value already is (no date cast, no timezone shifting). */
    public function fromDate(): string
    {
        return substr((string) $this->getRawOriginal('effective_from'), 0, 10);
    }

    public function toDate(): ?string
    {
        $v = $this->getRawOriginal('effective_to');

        return $v === null || $v === '' ? null : substr((string) $v, 0, 10);
    }

    public function status(string $today): string
    {
        return FareRules::status($this->fromDate(), $this->toDate(), $today);
    }

    /** @return array<string, string> the preview lines: km => "regular / discounted" */
    public function preview(array $kms = ['5', '10', '50']): array
    {
        $out = [];
        foreach ($kms as $km) {
            $out[$km] = [
                'regular' => FareRules::fare($this->attributesToArray(), $km, false),
                'discounted' => FareRules::fare($this->attributesToArray(), $km, true),
            ];
        }

        return $out;
    }
}
