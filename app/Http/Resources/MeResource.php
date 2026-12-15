<?php

namespace App\Http\Resources;

use App\Enums\FontScale;
use App\Enums\JobListLayout;
use App\Enums\JobListSort;
use App\Enums\JobListSortDirection;
use App\Enums\Role;
use App\Http\Middleware\AttachUserRoles;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class MeResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var list<Role>|null $roles */
        $roles = $request->attributes->get(AttachUserRoles::ATTRIBUTE);

        return [
            'id' => $this->id,
            'google_id' => $this->google_id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at,
            'roles' => array_map(
                static fn (Role $role): string => $role->value,
                is_array($roles) ? $roles : [],
            ),
            // Defaults for a user who has never saved a setting (no row yet).
            'settings' => [
                'showCompletedJobs' => $this->settings?->show_completed_jobs ?? false,
                'jobListSort' => ($this->settings?->job_list_sort ?? JobListSort::CreatedAt)->value,
                'jobListSortDirection' => ($this->settings?->job_list_sort_direction ?? JobListSortDirection::Newest)->value,
                'jobListLayout' => ($this->settings?->job_list_layout ?? JobListLayout::List)->value,
                'fontScale' => ($this->settings?->font_scale ?? FontScale::Default)->value,
            ],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
