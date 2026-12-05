<?php

namespace App\Http\Resources;

use App\Authorization\Capability;
use App\Authorization\RequestRoles;
use App\Models\DeliveryJobEdit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Readable audit entry for an authorised job field correction.
 *
 * @mixin DeliveryJobEdit
 */
class DeliveryJobEditResource extends JsonResource
{
    public static $wrap = null;

    /**
     * Mother-contact fields are redacted unless the caller may create/edit jobs.
     *
     * @var list<string>
     */
    private const array MOTHER_FIELDS = [
        'mother.name',
        'mother.phone',
        'mother.secondaryPhone',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DeliveryJobEdit $edit */
        $edit = $this->resource;
        $canSeeMother = RequestRoles::hasCapability($request, Capability::CreateJob);

        $changes = [];
        foreach ($edit->changes ?? [] as $change) {
            if (! is_array($change) || ! isset($change['field'])) {
                continue;
            }

            $field = (string) $change['field'];
            if (! $canSeeMother && in_array($field, self::MOTHER_FIELDS, true)) {
                continue;
            }

            $changes[] = [
                'field' => $field,
                'previous' => $change['previous'] ?? null,
                'next' => $change['next'] ?? null,
            ];
        }

        return [
            'id' => $edit->id,
            'deliveryRequestId' => $edit->delivery_request_id,
            'deliveryLegId' => $edit->delivery_leg_id,
            'correctionReason' => $edit->correction_reason,
            'createdAt' => $edit->created_at?->toIso8601String(),
            'actor' => [
                'id' => $edit->actor_user_id,
                'name' => $edit->actor?->name,
                'email' => $edit->actor?->email,
            ],
            'changes' => $changes,
        ];
    }
}
