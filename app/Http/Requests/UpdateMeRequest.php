<?php

namespace App\Http\Requests;

use App\Enums\FontScale;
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
            'showCompletedJobs' => ['required_without_all:jobListSort,jobListLayout,jobListSortDirection,fontScale', 'boolean'],
            'jobListSort' => ['required_without_all:showCompletedJobs,jobListLayout,jobListSortDirection,fontScale', Rule::enum(JobListSort::class)],
            'jobListSortDirection' => ['required_without_all:showCompletedJobs,jobListSort,jobListLayout,fontScale', Rule::enum(JobListSortDirection::class)],
            'jobListLayout' => ['required_without_all:showCompletedJobs,jobListSort,jobListSortDirection,fontScale', Rule::enum(JobListLayout::class)],
            'fontScale' => ['required_without_all:showCompletedJobs,jobListSort,jobListSortDirection,jobListLayout', Rule::enum(FontScale::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'showCompletedJobs.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection, jobListLayout or fontScale to change.',
            'jobListSort.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection, jobListLayout or fontScale to change.',
            'jobListSortDirection.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection, jobListLayout or fontScale to change.',
            'jobListLayout.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection, jobListLayout or fontScale to change.',
            'fontScale.required_without_all' => 'Send showCompletedJobs, jobListSort, jobListSortDirection, jobListLayout or fontScale to change.',
        ];
    }
}
