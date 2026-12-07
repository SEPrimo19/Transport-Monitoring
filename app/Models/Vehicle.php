<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Maps the existing Supabase `vehicles` table (schema owned by the Android repo's
 * supabase/migrations — do NOT create a Laravel migration for it).
 *
 * NOTE (mobile↔web alignment): `status` (active/maintenance/inactive) is the web
 * view; `is_active` is what RLS + mobile read. Keep them in sync on every write —
 * is_active := (status === 'active') — so a Maintenance/Inactive vehicle stops
 * showing to passengers. There is NO DB trigger; this app owns that rule.
 */
class Vehicle extends Model
{
    use BelongsToOrganization;

    /** vehicle_status enum in migration 20260702_015 — order = display order. */
    public const STATUSES = ['active', 'maintenance', 'inactive'];

    protected $table = 'vehicles';

    // Supabase uses UUID primary keys, not auto-increment integers.
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'plate_number',
        'fleet_code',
        'capacity_total',
        'has_front_seats',
        'is_active',
        'status',
        'fare_class',
        'organization_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'has_front_seats' => 'boolean',
        'capacity_total' => 'integer',
    ];

    /**
     * Is vehicles.has_front_seats there (Android migration 060 applied)? The vehicle admin must keep
     * working before it is. Checked once per request/app instance.
     */
    public static function hasSeatLayout(): bool
    {
        $app = app();
        if (! $app->bound('vehicles.seat_layout')) {
            $app->instance('vehicles.seat_layout', \Illuminate\Support\Facades\Schema::hasColumn('vehicles', 'has_front_seats'));
        }

        return (bool) $app->make('vehicles.seat_layout');
    }

    /** Tenant owner. Organization is the tenant root (NOT org-scoped). */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Bootstrap badge class for the current status. */
    public function statusBadge(): string
    {
        return match ($this->status) {
            'active' => 'text-bg-success',
            'maintenance' => 'text-bg-warning',
            'inactive' => 'text-bg-secondary',
            default => 'text-bg-light',
        };
    }
}
