<?php

namespace App\Models;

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
    'runs_weekdays',
    'runs_saturday',
    'runs_sunday',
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
        'runs_weekdays' => false,
        'runs_saturday' => false,
        'runs_sunday' => false,
        'runs_bank_holidays' => false,
        'active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'runs_weekdays' => 'boolean',
            'runs_saturday' => 'boolean',
            'runs_sunday' => 'boolean',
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
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
