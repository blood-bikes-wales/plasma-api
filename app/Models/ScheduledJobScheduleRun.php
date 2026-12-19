<?php

namespace App\Models;

use App\Enums\ScheduledRunOutcome;
use App\Enums\ScheduledRunSource;
use App\Models\Concerns\HasUuidPrimaryKey;
use Database\Factories\ScheduledJobScheduleRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Predicate: *this schedule was handled for this London date with this
 * outcome* (PLM-47/48). Unique on (schedule, date). A non-instantiated row
 * may later become instantiated; an instantiated row is final.
 */
#[Fillable([
    'schedule_id',
    'schedule_name',
    'run_date',
    'outcome',
    'rota_title',
    'detail',
    'source',
    'created_by_user_id',
])]
class ScheduledJobScheduleRun extends Model
{
    /** @use HasFactory<ScheduledJobScheduleRunFactory> */
    use HasFactory, HasUuidPrimaryKey;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'run_date' => 'date:Y-m-d',
            'outcome' => ScheduledRunOutcome::class,
            'source' => ScheduledRunSource::class,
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
     * @return HasMany<ScheduledJobScheduleRunRequest, $this>
     */
    public function requests(): HasMany
    {
        return $this->hasMany(ScheduledJobScheduleRunRequest::class, 'run_id')->orderBy('position');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
