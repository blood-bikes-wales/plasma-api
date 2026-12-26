<?php

namespace App\Http\Resources;

use App\Authorization\Capability;
use App\Authorization\RequestRoles;
use App\Enums\BloodBikeGroupHandoffEnd;
use App\Enums\JobType;
use App\Models\DeliveryLeg;
use App\Models\DeliveryRequest;
use App\Models\DeliveryRequestBloodBikeGroupHandoff;
use App\Models\Place;
use App\Models\ScheduledJobScheduleRun;
use App\Services\Jobs\DeliveryJobEditService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape for a Plasma delivery job (request aggregate or leg).
 *
 * @mixin DeliveryRequest|DeliveryLeg
 */
class DeliveryJobResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if ($this->resource instanceof DeliveryRequest) {
            return $this->requestToArray($request);
        }

        /** @var DeliveryLeg $leg */
        $leg = $this->resource;

        return $this->legToArray($request, $leg);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestToArray(Request $httpRequest): array
    {
        /** @var DeliveryRequest $job */
        $job = $this->resource;
        [$firstLeg, $lastLeg] = $job->endpointLegs();
        $collection = $firstLeg?->collectionPlace;
        $delivery = $lastLeg?->deliveryPlace;
        $sender = $job->senderParty;
        $motherParty = $job->milkDetail?->motherParty;
        $isRelay = $job->isRelay();

        return [
            'id' => $job->id,
            'reference' => $job->reference,
            'status' => $job->status->value,
            'jobType' => $job->job_type->value,
            'milkMillilitres' => $job->milkDetail?->milk_millilitres,
            'tagNumber' => $job->milkDetail?->tag_number,
            'isBereavement' => $job->is_bereavement,
            'hasMother' => $job->job_type === JobType::Milk && $motherParty !== null,
            'isRelay' => $isRelay,
            'parentJobId' => null,
            'legNumber' => null,
            'sender' => [
                'name' => $sender?->name,
                'phone' => $sender?->phone,
                'organisation' => $sender?->organisation,
            ],
            'mother' => $this->when(
                RequestRoles::hasCapability($httpRequest, Capability::CreateJob),
                fn () => $job->job_type === JobType::Milk && $motherParty !== null ? [
                    'name' => $motherParty?->name,
                    'phone' => $motherParty?->phone,
                    'secondaryPhone' => $motherParty?->phone_secondary,
                ] : null,
            ),
            'collection' => $this->placePayload(
                $collection,
                null,
                $this->bloodBikeGroupPayload($job, BloodBikeGroupHandoffEnd::Collection),
            ),
            'delivery' => $this->placePayload(
                $delivery,
                null,
                $this->bloodBikeGroupPayload($job, BloodBikeGroupHandoffEnd::Delivery),
            ),
            'estimatedCollectionAt' => null,
            'estimatedDeliveryAt' => null,
            'plannedArrivalAt' => null,
            'scheduledCollectionAt' => $job->scheduled_collection_at?->toIso8601String(),
            'needsMotherContact' => $this->when(
                RequestRoles::hasCapability($httpRequest, Capability::CreateJob),
                fn () => $job->needsMotherContact(),
            ),
            'contents' => $job->content_label_snapshot,
            'otherContents' => $job->other_contents,
            'serviceAreas' => $this->whenLoaded(
                'serviceAreas',
                fn () => $job->serviceAreas->pluck('code')->values()->all(),
                [],
            ),
            'createdAt' => $job->created_at?->toIso8601String(),
            'plannedRider' => null,
            'scheduledRun' => $this->scheduledRunPayload($job),
            'allocatedRider' => null,
            'collectionRecord' => null,
            'deliveryRecord' => null,
            'cancellation' => null,
            'legs' => $this->when(
                $isRelay && $job->relationLoaded('legs'),
                fn () => DeliveryJobResource::collection($job->legs),
            ),
            'waitingForLeg' => null,
            'allowedActions' => $job->allowedActionNames(),
            'revision' => app(DeliveryJobEditService::class)->revisionFor($job),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function legToArray(Request $httpRequest, DeliveryLeg $leg): array
    {
        $deliveryRequest = $leg->request;
        $collection = $leg->collectionPlace;
        $delivery = $leg->deliveryPlace;
        $shift = $leg->operationalShift;
        $rider = $shift?->rider;
        $sender = $deliveryRequest?->senderParty;
        $motherParty = $deliveryRequest?->milkDetail?->motherParty;
        $isRelayLeg = $leg->requestIsRelay();

        return [
            'id' => $leg->id,
            'reference' => $leg->reference,
            'status' => $leg->status->value,
            'jobType' => $deliveryRequest?->job_type->value,
            'milkMillilitres' => $deliveryRequest?->milkDetail?->milk_millilitres,
            'tagNumber' => $deliveryRequest?->milkDetail?->tag_number,
            'isBereavement' => (bool) ($deliveryRequest?->is_bereavement ?? false),
            'hasMother' => $deliveryRequest?->job_type === JobType::Milk && $motherParty !== null,
            'isRelay' => false,
            'parentJobId' => $leg->apiParentJobId(),
            'legNumber' => $leg->apiLegNumber(),
            'sender' => [
                'name' => $sender?->name,
                'phone' => $sender?->phone,
                'organisation' => $sender?->organisation,
            ],
            'mother' => $this->when(
                RequestRoles::hasCapability($httpRequest, Capability::CreateJob),
                fn () => $deliveryRequest?->job_type === JobType::Milk && $motherParty !== null ? [
                    'name' => $motherParty?->name,
                    'phone' => $motherParty?->phone,
                    'secondaryPhone' => $motherParty?->phone_secondary,
                ] : null,
            ),
            'collection' => $this->placePayload(
                $collection,
                $leg->collection_notes,
                $this->bloodBikeGroupPayload($deliveryRequest, BloodBikeGroupHandoffEnd::Collection),
            ),
            'delivery' => $this->placePayload(
                $delivery,
                $leg->delivery_notes,
                $this->bloodBikeGroupPayload($deliveryRequest, BloodBikeGroupHandoffEnd::Delivery),
            ),
            'estimatedCollectionAt' => $leg->estimated_collection_at?->toIso8601String(),
            'estimatedDeliveryAt' => $leg->estimated_delivery_at?->toIso8601String(),
            'plannedArrivalAt' => $leg->planned_arrival_at?->toIso8601String(),
            'scheduledCollectionAt' => $deliveryRequest?->scheduled_collection_at?->toIso8601String(),
            'needsMotherContact' => $this->when(
                RequestRoles::hasCapability($httpRequest, Capability::CreateJob),
                fn () => $leg->needsMotherContact(),
            ),
            'contents' => $deliveryRequest?->content_label_snapshot,
            'otherContents' => $deliveryRequest?->other_contents,
            'serviceAreas' => $deliveryRequest?->relationLoaded('serviceAreas')
                ? $deliveryRequest->serviceAreas->pluck('code')->values()->all()
                : [],
            'createdAt' => $leg->created_at?->toIso8601String(),
            'plannedRider' => $this->plannedRiderPayload($leg),
            'scheduledRun' => $this->scheduledRunPayload($deliveryRequest),
            'allocatedRider' => $leg->operational_shift_id === null ? null : [
                'id' => (string) ($rider?->external_id),
                'name' => $rider?->name,
                'shiftId' => $leg->operational_shift_id,
                'allocatedAt' => $leg->allocated_at?->toIso8601String(),
            ],
            'collectionRecord' => $leg->collected_at === null ? null : [
                'contentsConfirmed' => $leg->contents_confirmed,
                'receiptNumber' => $leg->receipt_number,
                'collectedAt' => $leg->collected_at?->toIso8601String(),
                ...($deliveryRequest?->job_type === JobType::Milk
                    ? ['tagNumber' => $deliveryRequest->milkDetail?->tag_number]
                    : []),
            ],
            'deliveryRecord' => $leg->delivered_at === null ? null : [
                'recipient' => $leg->no_recipient ? null : $leg->recipient,
                'noRecipient' => $leg->no_recipient,
                'deliveredAt' => $leg->delivered_at?->toIso8601String(),
            ],
            'cancellation' => $leg->cancelled_at === null ? null : [
                'reasonId' => $leg->cancellation_reason_id,
                'reason' => $leg->cancellation_reason_snapshot,
                'note' => $leg->cancellation_note,
                'cancelledAt' => $leg->cancelled_at?->toIso8601String(),
            ],
            'waitingForLeg' => $leg->waitingForLeg(),
            'allowedActions' => $leg->allowedActionNames(),
            'revision' => app(DeliveryJobEditService::class)->revisionFor($leg),
        ];
    }

    /**
     * @return array{id: string, name: string}|null
     */
    private function plannedRiderPayload(DeliveryLeg $leg): ?array
    {
        $rider = $leg->plannedRider;
        if ($rider === null) {
            return null;
        }

        return [
            'id' => (string) $rider->external_id,
            'name' => $rider->name,
        ];
    }

    /**
     * Set when the nightly scheduled run created this job (PLM-47).
     *
     * @return array{runDate: string, scheduleName: string, rotaTitle: string|null}|null
     */
    private function scheduledRunPayload(?DeliveryRequest $request): ?array
    {
        if ($request === null) {
            return null;
        }

        $run = $request->relationLoaded('scheduledRun')
            ? $request->scheduledRun
            : $request->scheduledRun()->first();

        if (! $run instanceof ScheduledJobScheduleRun) {
            return null;
        }

        return [
            'runDate' => $run->run_date->toDateString(),
            'scheduleName' => $run->schedule_name,
            'rotaTitle' => $run->rota_title,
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

    /**
     * @return array{id: string, name: string}|null
     */
    private function bloodBikeGroupPayload(
        ?DeliveryRequest $request,
        BloodBikeGroupHandoffEnd $end,
    ): ?array {
        if ($request === null) {
            return null;
        }

        $handoffs = $request->relationLoaded('bloodBikeGroupHandoffs')
            ? $request->bloodBikeGroupHandoffs
            : $request->bloodBikeGroupHandoffs()->get();

        /** @var DeliveryRequestBloodBikeGroupHandoff|null $handoff */
        $handoff = $handoffs->first(
            fn (DeliveryRequestBloodBikeGroupHandoff $row): bool => $row->end === $end,
        );

        if ($handoff === null) {
            return null;
        }

        return [
            'id' => $handoff->blood_bike_group_id,
            'name' => $handoff->name_snapshot,
        ];
    }
}
