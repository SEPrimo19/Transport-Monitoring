<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Maps public.route_places (migration 052): a named place (barangay, village, terminal) along one route,
 * with its distance in metres along the route polyline. Tenant table: org-scoped. Mass assignment is
 * closed; controllers build rows with forceFill. The organization comes from the route (a database
 * trigger stamps it too).
 */
class RoutePlace extends Model
{
    use BelongsToOrganization;
    use HasUuids;

    protected $table = 'route_places';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'distance_m' => 'integer',
        'is_hidden' => 'boolean',
    ];

    public function distanceKm(): string
    {
        return number_format($this->distance_m / 1000, 2);
    }
}
