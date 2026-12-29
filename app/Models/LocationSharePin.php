<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one confirmed pin for a location share.
 */
#[Fillable([
    'location_share_id',
    'latitude',
    'longitude',
])]
class LocationSharePin extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'location_share_id';

    protected $keyType = 'string';

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<LocationShare, $this>
     */
    public function share(): BelongsTo
    {
        return $this->belongsTo(LocationShare::class, 'location_share_id');
    }
}
