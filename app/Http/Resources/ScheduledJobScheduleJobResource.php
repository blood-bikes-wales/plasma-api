<?php

namespace App\Http\Resources;

use App\Models\Place;
use App\Models\ScheduledJobScheduleJob;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape for one fixed job under a recurring run template (PLM-46): the
 * same facts as a live standard/milk job, plus its own pickup time.
 *
 * @mixin ScheduledJobScheduleJob
 */
class ScheduledJobScheduleJobResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ScheduledJobScheduleJob $job */
        $job = $this->resource;

        return [
            'id' => $job->id,
            'position' => $job->position,
            'jobType' => $job->job_type->value,
            'pickupTime' => $job->pickup_time,
            'sender' => [
                'name' => $job->senderParty?->name,
                'phone' => $job->senderParty?->phone,
                'organisation' => $job->senderParty?->organisation,
            ],
            'mother' => $job->job_type->value === 'milk' && $job->motherParty !== null ? [
                'name' => $job->motherParty?->name,
                'phone' => $job->motherParty?->phone,
                'secondaryPhone' => $job->motherParty?->phone_secondary,
            ] : null,
            'milkMillilitres' => $job->milk_millilitres,
            'isBereavement' => $job->is_bereavement,
            'collection' => $this->placePayload(
                $job->collectionPlace,
                $job->collection_notes,
                $job->collectionBloodBikeGroup ? [
                    'id' => $job->collectionBloodBikeGroup->id,
                    'name' => $job->collectionBloodBikeGroup->name,
                ] : null,
            ),
            'delivery' => $this->placePayload(
                $job->deliveryPlace,
                $job->delivery_notes,
                $job->deliveryBloodBikeGroup ? [
                    'id' => $job->deliveryBloodBikeGroup->id,
                    'name' => $job->deliveryBloodBikeGroup->name,
                ] : null,
            ),
            'contents' => $job->content_label_snapshot,
            'otherContents' => $job->other_contents,
        ];
    }

    /**
     * @param  array{id: string, name: string}|null  $bloodBikeGroup
     * @return array<string, mixed>
     */
    private function placePayload(?Place $place, ?string $notes, ?array $bloodBikeGroup = null): array
    {
        return [
            'placeId' => $place?->external_id,
            'address' => $place?->address,
            'postcode' => $place?->postcode,
            'latitude' => $place?->latitude,
            'longitude' => $place?->longitude,
            'what3words' => $place?->what3words,
            'notes' => $notes,
            'bloodBikeGroup' => $bloodBikeGroup,
        ];
    }
}
