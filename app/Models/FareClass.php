<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Schema;

/**
 * Maps public.fare_classes (migration 052): the global list of vehicle fare classes. Not a tenant table.
 * Maintained by SQL/seed for now (there is no admin screen); the web admin only reads it.
 */
class FareClass extends Model
{
    protected $table = 'fare_classes';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = ['is_active' => 'boolean'];

    /** @return \Illuminate\Support\Collection<int, static> active classes, in label order */
    public static function active()
    {
        if (! static::available()) {
            return collect();
        }

        return static::query()->where('is_active', true)->orderBy('label')->get();
    }

    /**
     * Are the fare tables and vehicles.fare_class there (migration 052 applied)? The vehicle admin must keep
     * working before it is. Checked once per request/app instance, not on every call.
     */
    public static function available(): bool
    {
        $app = app();
        if (! $app->bound('fares.available')) {
            $app->instance('fares.available', Schema::hasTable('fare_classes') && Schema::hasColumn('vehicles', 'fare_class'));
        }

        return (bool) $app->make('fares.available');
    }

    /** Show a friendly page instead of a QueryException when the fare tables are not there yet. */
    public static function requireFareTables(): void
    {
        foreach (['fare_classes', 'fare_schedules', 'fare_fixed_fares', 'route_places'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new HttpResponseException(response()->view('fares.not_ready'));
            }
        }
    }
}
