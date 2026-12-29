<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One time-limited invitation for a person at a pickup to pin their location.
 */
#[Fillable([
    'created_by_user_id',
    'token_hash',
    'expires_at',
    'revoked_at',
])]
class LocationShare extends Model
{
    use HasUuidPrimaryKey;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return HasOne<LocationSharePin, $this>
     */
    public function pin(): HasOne
    {
        return $this->hasOne(LocationSharePin::class, 'location_share_id');
    }
}
