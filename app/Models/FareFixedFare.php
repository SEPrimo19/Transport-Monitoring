<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps public.fare_fixed_fares (migration 052): a provider-entered fare for one place pair on a route.
 * Tenant table: org-scoped, and the organization is forced from the session on create (trait).
 * Mass assignment is closed; the controller builds rows with forceFill.
 */
class FareFixedFare extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    protected $table = 'fare_fixed_fares';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = [
        'regular_fare' => 'decimal:2',
        'discounted_fare' => 'decimal:2',
    ];

    public function fromDate(): string
    {
        return substr((string) $this->getRawOriginal('effective_from'), 0, 10);
    }

    public function toDate(): ?string
    {
        $v = $this->getRawOriginal('effective_to');

        return $v === null || $v === '' ? null : substr((string) $v, 0, 10);
    }
}
