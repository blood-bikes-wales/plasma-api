<?php

namespace App\Services\Users;

use App\Enums\FontScale;
use App\Enums\JobListLayout;
use App\Enums\JobListSort;
use App\Enums\JobListSortDirection;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Support\Str;

final class UserSettingsService
{
    /**
     * Whether the user wants completed jobs older than 24 hours listed too.
     * A user who has never saved a setting has no row, which means false.
     */
    public function showCompletedJobs(User $user): bool
    {
        return $user->settings?->show_completed_jobs ?? false;
    }

    /**
     * Preferred job list order. No settings row means date created.
     */
    public function jobListSort(User $user): JobListSort
    {
        return $user->settings?->job_list_sort ?? JobListSort::CreatedAt;
    }

    /**
     * Preferred chronological direction. No settings row means newest first.
     */
    public function jobListSortDirection(User $user): JobListSortDirection
    {
        return $user->settings?->job_list_sort_direction ?? JobListSortDirection::Newest;
    }

    /**
     * Preferred Jobs board layout. No settings row means list.
     */
    public function jobListLayout(User $user): JobListLayout
    {
        return $user->settings?->job_list_layout ?? JobListLayout::List;
    }

    /**
     * Preferred UI text size. No settings row means default.
     */
    public function fontScale(User $user): FontScale
    {
        return $user->settings?->font_scale ?? FontScale::Default;
    }

    /**
     * Change the caller's own settings. One INSERT ... ON CONFLICT (user_id) DO UPDATE, so two
     * first writes racing each other cannot hit the unique index and fail; the loser just
     * updates. upsert() skips model events, so the uuid is generated here (the row keeps its
     * original id when it already exists).
     *
     * Only columns present in `$changes` are updated on conflict; missing keys use defaults
     * on insert so a first write of one setting does not wipe the others.
     *
     * @param  array{show_completed_jobs?: bool, job_list_sort?: string, job_list_sort_direction?: string, job_list_layout?: string, font_scale?: string}  $changes
     */
    public function update(User $user, array $changes): void
    {
        if ($changes === []) {
            return;
        }

        $now = now();

        $row = [
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'show_completed_jobs' => $changes['show_completed_jobs'] ?? false,
            'job_list_sort' => $changes['job_list_sort'] ?? JobListSort::CreatedAt->value,
            'job_list_sort_direction' => $changes['job_list_sort_direction'] ?? JobListSortDirection::Newest->value,
            'job_list_layout' => $changes['job_list_layout'] ?? JobListLayout::List->value,
            'font_scale' => $changes['font_scale'] ?? FontScale::Default->value,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $updateColumns = ['updated_at'];
        if (array_key_exists('show_completed_jobs', $changes)) {
            $updateColumns[] = 'show_completed_jobs';
        }
        if (array_key_exists('job_list_sort', $changes)) {
            $updateColumns[] = 'job_list_sort';
        }
        if (array_key_exists('job_list_sort_direction', $changes)) {
            $updateColumns[] = 'job_list_sort_direction';
        }
        if (array_key_exists('job_list_layout', $changes)) {
            $updateColumns[] = 'job_list_layout';
        }
        if (array_key_exists('font_scale', $changes)) {
            $updateColumns[] = 'font_scale';
        }

        UserSetting::query()->upsert([$row], ['user_id'], $updateColumns);

        // The relation may have been read earlier in this request (or be cached as "no row").
        $user->unsetRelation('settings');
    }

    public function updateShowCompletedJobs(User $user, bool $show): void
    {
        $this->update($user, ['show_completed_jobs' => $show]);
    }
}
