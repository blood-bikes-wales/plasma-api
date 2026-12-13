<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Database\Factories\BloodBikeGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One choice in the blood bike groups catalog, managed by trustees.
 *
 * Requests store a handoff row with blood_bike_group_id plus name_snapshot, so
 * renaming or retiring an entry never changes existing jobs.
 */
#[Fillable([
    'name',
    'active',
    'sort_order',
])]
class BloodBikeGroup extends Model
{
    /** @use HasFactory<BloodBikeGroupFactory> */
    use HasFactory, HasUuidPrimaryKey;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
