<?php

namespace App\Models;

use App\Enums\BloodBikeGroupHandoffEnd;
use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Optional handoff: this request's overall collection or delivery end is with
 * another blood bike group. Absence of a row means that end is not a group handoff.
 */
#[Fillable([
    'delivery_request_id',
    'end',
    'blood_bike_group_id',
    'name_snapshot',
])]
class DeliveryRequestBloodBikeGroupHandoff extends Model
{
    use HasUuidPrimaryKey;

    protected $table = 'delivery_request_blood_bike_group_handoffs';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'end' => BloodBikeGroupHandoffEnd::class,
        ];
    }

    /**
     * @return BelongsTo<DeliveryRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(DeliveryRequest::class, 'delivery_request_id');
    }

    /**
     * @return BelongsTo<BloodBikeGroup, $this>
     */
    public function bloodBikeGroup(): BelongsTo
    {
        return $this->belongsTo(BloodBikeGroup::class, 'blood_bike_group_id');
    }
}
