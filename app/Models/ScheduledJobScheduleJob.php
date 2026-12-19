<?php

namespace App\Models;

use App\Enums\JobType;
use App\Models\Concerns\HasUuidPrimaryKey;
use Database\Factories\ScheduledJobScheduleJobFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fixed job under a scheduled run: the same facts as a live standard or
 * milk job, minus scheduledCollectionAt/plannedRiderId, plus its own pickup
 * time (a clock time applied to the run date).
 */
#[Fillable([
    'schedule_id',
    'position',
    'job_type',
    'pickup_time',
    'sender_party_id',
    'mother_party_id',
    'milk_millilitres',
    'is_bereavement',
    'collection_place_id',
    'delivery_place_id',
    'collection_notes',
    'delivery_notes',
    'collection_blood_bike_group_id',
    'delivery_blood_bike_group_id',
    'content_type_id',
    'content_label_snapshot',
    'other_contents',
])]
class ScheduledJobScheduleJob extends Model
{
    /** @use HasFactory<ScheduledJobScheduleJobFactory> */
    use HasFactory, HasUuidPrimaryKey;

    protected $table = 'scheduled_job_schedule_jobs';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'job_type' => 'standard',
        'is_bereavement' => false,
        'position' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'job_type' => JobType::class,
            'is_bereavement' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<ScheduledJobSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ScheduledJobSchedule::class, 'schedule_id');
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function senderParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'sender_party_id');
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function motherParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'mother_party_id');
    }

    /**
     * @return BelongsTo<Place, $this>
     */
    public function collectionPlace(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'collection_place_id');
    }

    /**
     * @return BelongsTo<Place, $this>
     */
    public function deliveryPlace(): BelongsTo
    {
        return $this->belongsTo(Place::class, 'delivery_place_id');
    }

    /**
     * @return BelongsTo<BloodBikeGroup, $this>
     */
    public function collectionBloodBikeGroup(): BelongsTo
    {
        return $this->belongsTo(BloodBikeGroup::class, 'collection_blood_bike_group_id');
    }

    /**
     * @return BelongsTo<BloodBikeGroup, $this>
     */
    public function deliveryBloodBikeGroup(): BelongsTo
    {
        return $this->belongsTo(BloodBikeGroup::class, 'delivery_blood_bike_group_id');
    }

    /**
     * @return BelongsTo<JobContentType, $this>
     */
    public function contentType(): BelongsTo
    {
        return $this->belongsTo(JobContentType::class, 'content_type_id');
    }
}
