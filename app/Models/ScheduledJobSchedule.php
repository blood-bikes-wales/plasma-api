<?php

namespace App\Models;

use App\Enums\Weekday;
use App\Models\Concerns\HasUuidPrimaryKey;
use Database\Factories\ScheduledJobScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recurring run template (PLM-46), trustee/admin-managed. Never allocatable
 * on its own: PLM-47/48 turn a fixed job into an ordinary delivery_requests
 * row on a matching day.
 */
#[Fillable([
    'name',
    'runs_bank_holidays',
    'runs_on_date',
    'rota_title',
    'active',
    'created_by_user_id',
])]
class ScheduledJobSchedule extends Model
{
    /** @use HasFactory<ScheduledJobScheduleFactory> */
    use HasFactory, HasUuidPrimaryKey;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'runs_bank_holidays' => false,
        'active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'runs_bank_holidays' => 'boolean',
            'runs_on_date' => 'date:Y-m-d',
            'active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ScheduledJobScheduleJob, $this>
     */
    public function jobs(): HasMany
    {
        return $this->hasMany(ScheduledJobScheduleJob::class, 'schedule_id')->orderBy('position');
    }

    /**
     * @return HasMany<ScheduledJobScheduleDay, $this>
     */
    public function days(): HasMany
    {
        return $this->hasMany(ScheduledJobScheduleDay::class, 'scheduled_job_schedule_id')
            ->orderBy('day_of_week');
    }

    /**
     * @return BelongsToMany<ServiceArea, $this>
     */
    public function serviceAreas(): BelongsToMany
    {
        return $this->belongsToMany(
            ServiceArea::class,
            'scheduled_job_schedule_service_areas',
            'scheduled_job_schedule_id',
            'service_area_id',
        );
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Ordered weekday slugs (monday…sunday) this schedule runs on.
     *
     * @return list<string>
     */
    public function daySlugs(): array
    {
        return $this->days
            ->map(static function (ScheduledJobScheduleDay $day): ?string {
                $weekday = $day->day_of_week;
                if (! $weekday instanceof Weekday) {
                    return null;
                }

                return $weekday->slug();
            })
            ->filter()
            ->values()
            ->all();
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
