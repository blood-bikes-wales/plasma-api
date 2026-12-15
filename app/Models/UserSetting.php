<?php

namespace App\Models;

use App\Enums\FontScale;
use App\Enums\JobListLayout;
use App\Enums\JobListSort;
use App\Enums\JobListSortDirection;
use App\Models\Concerns\HasUuidPrimaryKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of preferences per user. Absent row = defaults, see UserSettingsService.
 */
#[Fillable([
    'user_id',
    'show_completed_jobs',
    'job_list_sort',
    'job_list_sort_direction',
    'job_list_layout',
    'font_scale',
])]
class UserSetting extends Model
{
    use HasUuidPrimaryKey;

    /**
     * Mirrors the column defaults so a freshly created model reads as the defaults.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'show_completed_jobs' => false,
        'job_list_sort' => 'createdAt',
        'job_list_sort_direction' => 'newest',
        'job_list_layout' => 'list',
        'font_scale' => 'default',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'show_completed_jobs' => 'boolean',
            'job_list_sort' => JobListSort::class,
            'job_list_sort_direction' => JobListSortDirection::class,
            'job_list_layout' => JobListLayout::class,
            'font_scale' => FontScale::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
