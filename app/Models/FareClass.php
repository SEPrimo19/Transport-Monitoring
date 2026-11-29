<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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
        return static::query()->where('is_active', true)->orderBy('label')->get();
    }
}
