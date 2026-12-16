<?php

namespace App\Models;

use App\Enums\Weekday;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One weekday a recurring run template fires on (PLM-46). Predicate: *this
 * schedule runs on this ISO weekday*. Bank holidays are a separate fact on
 * the schedule header, not a day row.
 *
 * Composite PK is (scheduled_job_schedule_id, day_of_week); Eloquent is only
 * used for insert/delete/read via the parent relation, never find($id).
 */
class ScheduledJobScheduleDay extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'scheduled_job_schedule_id',
        'day_of_week',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day_of_week' => Weekday::class,
        ];
    }

    /**
     * @return BelongsTo<ScheduledJobSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ScheduledJobSchedule::class, 'scheduled_job_schedule_id');
    }
}
