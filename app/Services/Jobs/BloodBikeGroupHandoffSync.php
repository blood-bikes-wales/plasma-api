<?php

namespace App\Services\Jobs;

use App\Enums\BloodBikeGroupHandoffEnd;
use App\Models\BloodBikeGroup;
use App\Models\DeliveryRequest;
use App\Models\DeliveryRequestBloodBikeGroupHandoff;
use Illuminate\Validation\ValidationException;

/**
 * Upsert or clear a request-end blood bike group handoff.
 */
final class BloodBikeGroupHandoffSync
{
    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>|null  $changes
     */
    public function sync(
        DeliveryRequest $request,
        BloodBikeGroupHandoffEnd $end,
        mixed $groupId,
        ?array &$changes = null,
    ): void {
        $field = $end === BloodBikeGroupHandoffEnd::Collection
            ? 'collection.bloodBikeGroup'
            : 'delivery.bloodBikeGroup';

        $existing = $request->bloodBikeGroupHandoffs
            ->first(fn (DeliveryRequestBloodBikeGroupHandoff $row): bool => $row->end === $end);

        $previous = $existing === null ? null : [
            'id' => $existing->blood_bike_group_id,
            'name' => $existing->name_snapshot,
        ];

        if ($groupId === null || $groupId === '') {
            if ($existing !== null) {
                $existing->delete();
                $request->unsetRelation('bloodBikeGroupHandoffs');
                $request->load('bloodBikeGroupHandoffs');
                if ($changes !== null) {
                    $this->recordChange($changes, $field, $previous, null);
                }
            }

            return;
        }

        if (! is_string($groupId)) {
            throw ValidationException::withMessages([
                $end === BloodBikeGroupHandoffEnd::Collection
                    ? 'collection.bloodBikeGroupId'
                    : 'delivery.bloodBikeGroupId' => ['Choose a blood bike group from the list.'],
            ]);
        }

        $group = BloodBikeGroup::query()
            ->whereKey($groupId)
            ->where('active', true)
            ->first();

        if ($group === null) {
            throw ValidationException::withMessages([
                $end === BloodBikeGroupHandoffEnd::Collection
                    ? 'collection.bloodBikeGroupId'
                    : 'delivery.bloodBikeGroupId' => ['Choose a blood bike group from the list.'],
            ]);
        }

        $next = ['id' => $group->id, 'name' => $group->name];

        if ($existing !== null
            && $existing->blood_bike_group_id === $group->id
            && $existing->name_snapshot === $group->name
        ) {
            return;
        }

        if ($existing === null) {
            DeliveryRequestBloodBikeGroupHandoff::query()->create([
                'delivery_request_id' => $request->id,
                'end' => $end,
                'blood_bike_group_id' => $group->id,
                'name_snapshot' => $group->name,
            ]);
        } else {
            $existing->fill([
                'blood_bike_group_id' => $group->id,
                'name_snapshot' => $group->name,
            ])->save();
        }

        $request->unsetRelation('bloodBikeGroupHandoffs');
        $request->load('bloodBikeGroupHandoffs');

        if ($changes !== null) {
            $this->recordChange($changes, $field, $previous, $next);
        }
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function recordChange(array &$changes, string $field, mixed $previous, mixed $next): void
    {
        if ($previous === $next) {
            return;
        }

        $changes[] = [
            'field' => $field,
            'previous' => $previous,
            'next' => $next,
        ];
    }
}
