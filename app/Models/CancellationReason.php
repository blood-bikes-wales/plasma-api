<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use App\Support\OtherContents;
use Database\Factories\CancellationReasonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One choice in the cancellation reasons catalog, managed by trustees.
 *
 * Cancelled legs store cancellation_reason_id plus cancellation_reason_snapshot,
 * so renaming or retiring an entry never changes existing jobs.
 */
#[Fillable([
    'name',
    'active',
    'sort_order',
])]
class CancellationReason extends Model
{
    /** @use HasFactory<CancellationReasonFactory> */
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

    /**
     * "Other" is the one reason that must be explained in the cancellation note.
     */
    public function requiresNote(): bool
    {
        return OtherContents::isOtherName($this->name);
    }
}
