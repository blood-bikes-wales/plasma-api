<?php

namespace App\Http\Resources;

use App\Authorization\Capability;
use App\Authorization\RequestRoles;
use App\Models\CancellationReason;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CancellationReason
 */
class CancellationReasonResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            $this->mergeWhen(
                RequestRoles::hasCapability($request, Capability::ManageCancellationReasons),
                fn (): array => [
                    'active' => $this->active,
                    'sortOrder' => $this->sort_order,
                ],
            ),
        ];
    }
}
