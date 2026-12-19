<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Predicate: *this live request was created by this scheduled run for the
 * template job at this position*. At most one row per request.
 */
#[Fillable([
    'delivery_request_id',
    'run_id',
    'position',
])]
class ScheduledJobScheduleRunRequest extends Model
{
    protected $table = 'scheduled_job_schedule_run_requests';

    protected $primaryKey = 'delivery_request_id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ScheduledJobScheduleRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ScheduledJobScheduleRun::class, 'run_id');
    }

    /**
     * @return BelongsTo<DeliveryRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(DeliveryRequest::class, 'delivery_request_id');
    }
}
