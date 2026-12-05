<?php

namespace App\Models;

use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable audit row for an authorised edit of a delivery request / leg.
 *
 * @property list<array{field: string, previous: mixed, next: mixed}> $changes
 */
#[Fillable([
    'delivery_request_id',
    'delivery_leg_id',
    'actor_user_id',
    'correction_reason',
    'changes',
])]
class DeliveryJobEdit extends Model
{
    use HasUuidPrimaryKey;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $edit): void {
            if ($edit->created_at !== null) {
                return;
            }

            $edit->created_at = now();
        });
    }

    /**
     * @return BelongsTo<DeliveryRequest, $this>
     */
    public function deliveryRequest(): BelongsTo
    {
        return $this->belongsTo(DeliveryRequest::class, 'delivery_request_id');
    }

    /**
     * @return BelongsTo<DeliveryLeg, $this>
     */
    public function deliveryLeg(): BelongsTo
    {
        return $this->belongsTo(DeliveryLeg::class, 'delivery_leg_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
