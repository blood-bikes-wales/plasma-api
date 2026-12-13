<?php

namespace App\Http\Requests;

use App\Enums\JobListLayout;
use App\Enums\JobListSort;
use App\Enums\JobListSortDirection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Edits the signed-in user's own profile settings. Any authenticated user may do so: the
 * target is always the caller, never an id from the request. At least one known setting
 * must be present; fields may be patched independently.
 */
class UpdateMeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'showCompletedJobs' => ['required_without_all:jobListSort,jobListLayout,jobListSortDirection', 'boolean'],
            'jobListSort' => ['required_without_all:showCompletedJobs,jobListLayout,jobListSortDirection', Rule::enum(JobListSort::class)],
            'jobListSortDirection' => ['required_without_all:showCompletedJobs,jobListSort,jobListLayout', Rule::enum(JobListSortDirection::class)],
            'jobListLayout' => ['required_without_all:showCompletedJobs,jobListSort,jobListSortDirection', Rule::enum(JobListLayout::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'showCompletedJobs.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection or jobListLayout to change.',
            'jobListSort.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection or jobListLayout to change.',
            'jobListSortDirection.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection or jobListLayout to change.',
            'jobListLayout.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection or jobListLayout to change.',
        ];
    }
}
