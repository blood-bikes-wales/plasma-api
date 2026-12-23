<?php

namespace App\Services\Jobs;

use App\Enums\BloodBikeGroupHandoffEnd;
use App\Enums\JobStatus;
use App\Enums\JobType;
use App\Models\DeliveryJobEdit;
use App\Models\DeliveryLeg;
use App\Models\DeliveryRequest;
use App\Models\JobContentType;
use App\Models\MilkJobDetail;
use App\Models\Party;
use App\Models\Place;
use App\Models\ScheduledJobScheduleRunRequest;
use App\Models\ServiceArea;
use App\Models\User;
use App\Rules\FutureMilkCollection;
use App\Services\Riders\RiderResolver;
use App\Support\MilkContents;
use App\Support\OtherContents;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Authorised field corrections for delivery requests / legs.
 *
 * Does not allocate, collect, deliver, cancel, or reopen a job.
 */
final class DeliveryJobEditService
{
    /**
     * Recorded collection/delivery fields that require a correction reason when changed.
     *
     * @var list<string>
     */
    private const array CORRECTION_FIELDS = [
        'collectionRecord.contentsConfirmed',
        'collectionRecord.receiptNumber',
        'collectionRecord.collectedAt',
        'collectionRecord.tagNumber',
        'deliveryRecord.recipient',
        'deliveryRecord.noRecipient',
        'deliveryRecord.deliveredAt',
    ];

    public function __construct(
        private readonly DeliveryJobService $jobs,
        private readonly RiderResolver $riders,
    ) {}

    /**
     * Opaque revision covering shared request data and every leg (including lifecycle fields).
     */
    public function revisionFor(DeliveryRequest|DeliveryLeg $job): string
    {
        $request = $job instanceof DeliveryRequest ? $job : $job->request;
        if ($request === null) {
            abort(404);
        }

        $request->loadMissing([
            'senderParty',
            'milkDetail.motherParty',
            'serviceAreas',
            'legs.collectionPlace',
            'legs.deliveryPlace',
            'legs.plannedRider',
        ]);

        $payload = [
            'request' => [
                'id' => $request->id,
                'status' => $request->status->value,
                'jobType' => $request->job_type->value,
                'isBereavement' => $request->is_bereavement,
                'contents' => $request->content_label_snapshot,
                'otherContents' => $request->other_contents,
                'contentTypeId' => $request->content_type_id,
                'scheduledCollectionAt' => $this->iso($request->scheduled_collection_at),
                'updatedAt' => $this->iso($request->updated_at),
                'sender' => $this->partySnapshot($request->senderParty),
                'milkMillilitres' => $request->milkDetail?->milk_millilitres,
                'tagNumber' => $request->milkDetail?->tag_number,
                'mother' => $this->partySnapshot($request->milkDetail?->motherParty),
                'serviceAreas' => $request->serviceAreas->pluck('code')->sort()->values()->all(),
            ],
            'legs' => $request->legs
                ->sortBy('leg_number')
                ->values()
                ->map(fn (DeliveryLeg $leg): array => [
                    'id' => $leg->id,
                    'legNumber' => $leg->leg_number,
                    'status' => $leg->status->value,
                    'updatedAt' => $this->iso($leg->updated_at),
                    'collectionPlaceId' => $leg->collection_place_id,
                    'deliveryPlaceId' => $leg->delivery_place_id,
                    'collection' => $this->placeSnapshot($leg->collectionPlace),
                    'delivery' => $this->placeSnapshot($leg->deliveryPlace),
                    'collectionNotes' => $leg->collection_notes,
                    'deliveryNotes' => $leg->delivery_notes,
                    'estimatedCollectionAt' => $this->iso($leg->estimated_collection_at),
                    'estimatedDeliveryAt' => $this->iso($leg->estimated_delivery_at),
                    'operationalShiftId' => $leg->operational_shift_id,
                    'plannedRiderId' => $leg->planned_rider_id,
                    'allocatedAt' => $this->iso($leg->allocated_at),
                    'contentsConfirmed' => $leg->contents_confirmed,
                    'receiptNumber' => $leg->receipt_number,
                    'collectedAt' => $this->iso($leg->collected_at),
                    'recipient' => $leg->recipient,
                    'noRecipient' => $leg->no_recipient,
                    'deliveredAt' => $this->iso($leg->delivered_at),
                    'cancellationReasonId' => $leg->cancellation_reason_id,
                    'cancellationReason' => $leg->cancellation_reason_snapshot,
                    'cancellationNote' => $leg->cancellation_note,
                    'cancelledAt' => $this->iso($leg->cancelled_at),
                ])
                ->all(),
        ];

        return hash('sha256', (string) json_encode($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(User $actor, DeliveryRequest|DeliveryLeg $job, array $payload): DeliveryRequest|DeliveryLeg
    {
        return DB::transaction(function () use ($actor, $job, $payload): DeliveryRequest|DeliveryLeg {
            $lockedRequest = $this->lockRequestGraph($job);
            $targetLeg = $job instanceof DeliveryLeg
                ? $lockedRequest->legs->firstWhere('id', $job->id)
                : null;

            if ($job instanceof DeliveryLeg && $targetLeg === null) {
                throw ValidationException::withMessages([
                    'job' => ['The selected job is invalid.'],
                ]);
            }

            $currentRevision = $this->revisionFor($lockedRequest);
            if (($payload['revision'] ?? null) !== $currentRevision) {
                throw new ConflictHttpException(
                    'This job was changed by someone else. Reload and try again.',
                );
            }

            $changes = [];
            $this->applyJobDetails($lockedRequest, $payload['jobDetails'] ?? null, $changes);
            $this->syncOtherContents($lockedRequest, $payload['jobDetails'] ?? null, $changes);
            $this->applyStops($lockedRequest, $targetLeg, $payload, $changes);
            if (array_key_exists('plannedRiderId', $payload)) {
                $this->applyPlannedRider($lockedRequest, $targetLeg, $payload['plannedRiderId'], $changes);
            }
            $this->bindTodaysPlannedShift($lockedRequest);
            $this->assertPlannedRiderStillFuture($lockedRequest);
            $this->assertResultingState($lockedRequest);
            $this->assertJourneyOrdering($lockedRequest);

            if ($changes === []) {
                return $this->jobs->find($job instanceof DeliveryLeg ? $targetLeg : $lockedRequest);
            }

            $this->assertCorrectionReason($payload['correctionReason'] ?? null, $changes);

            $completed = $this->isCompleted($lockedRequest);
            $persist = function () use ($lockedRequest, $targetLeg, $actor, $payload, $changes): void {
                $lockedRequest->save();
                $lockedRequest->legs->each(function (DeliveryLeg $leg): void {
                    if (! $leg->isDirty()) {
                        return;
                    }
                    $leg->save();
                });

                DeliveryJobEdit::query()->create([
                    'delivery_request_id' => $lockedRequest->id,
                    'delivery_leg_id' => $targetLeg?->id,
                    'actor_user_id' => $actor->id,
                    'correction_reason' => $this->normaliseOptionalText($payload['correctionReason'] ?? null),
                    'changes' => array_values($changes),
                ]);
            };

            if ($completed) {
                DeliveryRequest::withoutTimestamps(function () use ($persist): void {
                    DeliveryLeg::withoutTimestamps($persist);
                });
            }

            if (! $completed) {
                $persist();
            }

            Log::info('Delivery job edited.', [
                'job_id' => $lockedRequest->id,
                'leg_id' => $targetLeg?->id,
                'user_id' => $actor->id,
                'change_count' => count($changes),
            ]);

            return $this->jobs->find($job instanceof DeliveryLeg ? $targetLeg->refresh() : $lockedRequest->refresh());
        });
    }

    /**
     * @return Collection<int, DeliveryJobEdit>
     */
    public function history(DeliveryRequest|DeliveryLeg $job): Collection
    {
        $requestId = $job instanceof DeliveryRequest ? $job->id : $job->request_id;

        return DeliveryJobEdit::query()
            ->with('actor')
            ->where('delivery_request_id', $requestId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    private function lockRequestGraph(DeliveryRequest|DeliveryLeg $job): DeliveryRequest
    {
        $requestId = $job instanceof DeliveryRequest ? $job->id : $job->request_id;

        /** @var DeliveryRequest|null $locked */
        $locked = DeliveryRequest::query()
            ->with([
                'senderParty',
                'milkDetail.motherParty',
                'contentType',
                'serviceAreas',
                'bloodBikeGroupHandoffs',
                'legs.collectionPlace',
                'legs.deliveryPlace',
                'legs.plannedRider',
            ])
            ->whereKey($requestId)
            ->lockForUpdate()
            ->first();

        if ($locked === null) {
            throw ValidationException::withMessages([
                'job' => ['The selected job is invalid.'],
            ]);
        }

        DeliveryLeg::query()
            ->where('request_id', $locked->id)
            ->lockForUpdate()
            ->get();

        return $locked->linkLegsToParent();
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyPlannedRider(
        DeliveryRequest $request,
        ?DeliveryLeg $targetLeg,
        mixed $externalId,
        array &$changes,
    ): void {
        $leg = $targetLeg ?? $request->legs->sortBy('leg_number')->first();
        if ($leg === null) {
            throw ValidationException::withMessages([
                'job' => ['This job has no journey legs to edit.'],
            ]);
        }

        $leg->loadMissing('plannedRider');
        $previous = $leg->plannedRider;
        $next = $externalId === null || $externalId === ''
            ? null
            : $this->riders->fromExternalId((int) $externalId);

        $this->recordChange(
            $changes,
            'plannedRider',
            $previous === null ? null : [
                'id' => (string) $previous->external_id,
                'name' => $previous->name,
            ],
            $next === null ? null : [
                'id' => (string) $next->external_id,
                'name' => $next->name,
            ],
        );

        $leg->planned_rider_id = $next?->id;
        $leg->setRelation('plannedRider', $next);
    }

    private function bindTodaysPlannedShift(DeliveryRequest $request): void
    {
        if (! $this->jobs->scheduleIsToday($request->scheduled_collection_at)) {
            return;
        }

        if (! $this->jobs->scheduleIsFuture($request->scheduled_collection_at)) {
            return;
        }

        foreach ($request->legs as $leg) {
            if ($leg->status !== JobStatus::New
                || $leg->planned_rider_id === null
                || $leg->operational_shift_id !== null
            ) {
                continue;
            }

            $shift = $this->jobs->activeShiftForRider($leg->planned_rider_id);
            if ($shift === null) {
                continue;
            }

            $leg->status = JobStatus::Allocated;
            $leg->operational_shift_id = $shift->id;
            $leg->allocated_at = now();
        }

        $this->jobs->applyLegStatusToRequest($request);
    }

    private function assertPlannedRiderStillFuture(DeliveryRequest $request): void
    {
        $planned = $request->legs->contains(
            static fn (DeliveryLeg $leg): bool => $leg->planned_rider_id !== null,
        );
        if (! $planned || $this->jobs->scheduleIsFuture($request->scheduled_collection_at)) {
            return;
        }

        // A scheduled run names its rider at 00:01, often after or close to the
        // pickup time, so the job must stay editable for the rest of the day.
        if (ScheduledJobScheduleRunRequest::query()->whereKey($request->id)->exists()) {
            return;
        }

        throw ValidationException::withMessages([
            'plannedRiderId' => ['A planned rider needs a collection time in the future.'],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyJobDetails(DeliveryRequest $request, ?array $details, array &$changes): void
    {
        if ($details === null) {
            return;
        }

        if (array_key_exists('jobType', $details)) {
            $next = JobType::from((string) $details['jobType']);
            $this->recordChange($changes, 'jobType', $request->job_type->value, $next->value);
            $request->job_type = $next;
        }

        $effectiveType = $request->job_type;

        if (array_key_exists('isBereavement', $details)) {
            $next = $effectiveType === JobType::Milk
                && filter_var($details['isBereavement'], FILTER_VALIDATE_BOOLEAN);
            $this->recordChange($changes, 'isBereavement', $request->is_bereavement, $next);
            $request->is_bereavement = $next;
        }

        if ($effectiveType === JobType::Standard) {
            $request->is_bereavement = false;
        }

        if (array_key_exists('sender', $details) && is_array($details['sender'])) {
            $this->applySender($request, $details['sender'], $changes);
        }

        if (array_key_exists('contents', $details)) {
            $this->applyContents($request, (string) $details['contents'], $changes);
        }

        if (array_key_exists('serviceAreas', $details) && is_array($details['serviceAreas'])) {
            $this->applyServiceAreas($request, array_values($details['serviceAreas']), $changes);
        }

        if (array_key_exists('scheduledCollectionAt', $details)) {
            $this->applyScheduledCollection($request, $details['scheduledCollectionAt'], $changes);
        }

        if (
            array_key_exists('milkMillilitres', $details)
            || array_key_exists('mother', $details)
            || array_key_exists('jobType', $details)
            || array_key_exists('contents', $details)
        ) {
            $this->applyMilkFields($request, $details, $changes);
        }
    }

    /**
     * @param  array<string, mixed>  $sender
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applySender(DeliveryRequest $request, array $sender, array &$changes): void
    {
        $party = $request->senderParty;
        if ($party === null) {
            throw ValidationException::withMessages([
                'jobDetails.sender' => ['This job has no caller to edit.'],
            ]);
        }

        $name = trim((string) ($sender['name'] ?? ''));
        $phone = trim((string) ($sender['phone'] ?? ''));
        $organisation = $this->normaliseOptionalText($sender['organisation'] ?? null);

        $this->recordChange($changes, 'sender.name', $party->name, $name);
        $this->recordChange($changes, 'sender.phone', $party->phone, $phone);
        $this->recordChange($changes, 'sender.organisation', $party->organisation, $organisation);

        if (
            $party->name === $name
            && $party->phone === $phone
            && $party->organisation === $organisation
        ) {
            return;
        }

        // Never mutate a party row that could be shared; create a dedicated caller for this request.
        $replacement = Party::query()->create([
            'name' => $name,
            'phone' => $phone,
            'organisation' => $organisation,
        ]);
        $request->sender_party_id = $replacement->id;
        $request->setRelation('senderParty', $replacement);
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyContents(DeliveryRequest $request, string $contents, array &$changes): void
    {
        $this->recordChange($changes, 'contents', $request->content_label_snapshot, $contents);

        if ($request->content_label_snapshot === $contents) {
            return;
        }

        $contentTypeId = JobContentType::query()
            ->where('name', $contents)
            ->where('active', true)
            ->value('id');

        if ($contentTypeId === null) {
            throw ValidationException::withMessages([
                'jobDetails.contents' => ['Choose the contents from the list.'],
            ]);
        }

        $request->content_type_id = $contentTypeId;
        $request->content_label_snapshot = $contents;
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function syncOtherContents(DeliveryRequest $request, ?array $details, array &$changes): void
    {
        $isOther = OtherContents::isOtherName($request->content_label_snapshot);
        $incomingSet = is_array($details) && array_key_exists('otherContents', $details);
        $incoming = $incomingSet ? OtherContents::normalise($details['otherContents']) : null;

        if (! $isOther && $incomingSet && $incoming !== null) {
            throw ValidationException::withMessages([
                'jobDetails.otherContents' => ['A description is only for the Other contents entry.'],
            ]);
        }

        $next = $isOther
            ? ($incomingSet ? $incoming : OtherContents::normalise($request->other_contents))
            : null;

        if ($isOther && $next === null) {
            throw ValidationException::withMessages([
                'jobDetails.otherContents' => ['Describe the other contents.'],
            ]);
        }

        $this->recordChange($changes, 'otherContents', $request->other_contents, $next);
        $request->other_contents = $next;
    }

    /**
     * @param  list<string>  $codes
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyServiceAreas(DeliveryRequest $request, array $codes, array &$changes): void
    {
        $normalized = array_values(array_unique(array_map(
            static fn (string $code): string => strtoupper($code),
            $codes,
        )));
        $previous = $request->serviceAreas->pluck('code')->sort()->values()->all();
        $nextSorted = collect($normalized)->sort()->values()->all();
        $this->recordChange($changes, 'serviceAreas', $previous, $nextSorted);

        if ($previous === $nextSorted) {
            return;
        }

        $ids = ServiceArea::query()
            ->whereIn('code', $normalized)
            ->pluck('id')
            ->all();

        $request->serviceAreas()->sync($ids);
        $request->load('serviceAreas');
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyScheduledCollection(DeliveryRequest $request, mixed $value, array &$changes): void
    {
        $next = $this->parseTimestamp($value);
        $previous = $request->scheduled_collection_at;
        $this->recordChange(
            $changes,
            'scheduledCollectionAt',
            $this->iso($previous),
            $this->iso($next),
        );

        if ($this->sameInstant($previous, $next)) {
            return;
        }

        if ($request->job_type === JobType::Milk && $next !== null) {
            $this->assertFutureMilkCollection($next);
        }

        $request->scheduled_collection_at = $next;
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyMilkFields(DeliveryRequest $request, array $details, array &$changes): void
    {
        $hasMilkQuantity = $request->job_type === JobType::Milk
            || MilkContents::isMilkName($request->content_label_snapshot);

        if (! $hasMilkQuantity) {
            $this->clearMilkDetail($request, $changes);

            return;
        }

        $milk = $request->milkDetail;
        $millilitres = array_key_exists('milkMillilitres', $details)
            ? $details['milkMillilitres']
            : $milk?->milk_millilitres;

        if ($millilitres === null) {
            throw ValidationException::withMessages([
                'jobDetails.milkMillilitres' => ['Enter how much milk is being moved.'],
            ]);
        }

        $nextMillilitres = (int) $millilitres;

        if ($request->job_type === JobType::Standard) {
            $existingMother = $milk?->motherParty;
            $this->recordChange($changes, 'milkMillilitres', $milk?->milk_millilitres, $nextMillilitres);
            $this->recordChange($changes, 'mother.name', $existingMother?->name, null);
            $this->recordChange($changes, 'mother.phone', $existingMother?->phone, null);
            $this->recordChange($changes, 'mother.secondaryPhone', $existingMother?->phone_secondary, null);
            $this->recordChange($changes, 'isBereavement', $request->is_bereavement, false);
            $request->is_bereavement = false;

            if ($milk === null) {
                $milk = MilkJobDetail::query()->create([
                    'delivery_request_id' => $request->id,
                    'milk_millilitres' => $nextMillilitres,
                    'mother_party_id' => null,
                ]);
                $request->setRelation('milkDetail', $milk->setRelation('motherParty', null));

                return;
            }

            if ((int) $milk->milk_millilitres !== $nextMillilitres || $milk->mother_party_id !== null) {
                $milk->milk_millilitres = $nextMillilitres;
                $milk->mother_party_id = null;
                $milk->save();
                $milk->setRelation('motherParty', null);
                $request->setRelation('milkDetail', $milk);
            }

            return;
        }

        $motherInput = array_key_exists('mother', $details) ? $details['mother'] : null;
        $existingMother = $milk?->motherParty;

        $motherName = is_array($motherInput)
            ? $this->normaliseOptionalText($motherInput['name'] ?? null)
            : $existingMother?->name;
        $motherPhone = is_array($motherInput)
            ? $this->normaliseOptionalText($motherInput['phone'] ?? null)
            : $existingMother?->phone;
        $motherSecondary = is_array($motherInput)
            ? $this->normaliseOptionalText($motherInput['secondaryPhone'] ?? null)
            : $existingMother?->phone_secondary;

        if ($motherName === null || $motherPhone === null) {
            throw ValidationException::withMessages([
                'jobDetails.mother' => ["Enter the mother's name and telephone."],
            ]);
        }

        $this->recordChange($changes, 'milkMillilitres', $milk?->milk_millilitres, $nextMillilitres);
        $this->recordChange($changes, 'mother.name', $existingMother?->name, $motherName);
        $this->recordChange($changes, 'mother.phone', $existingMother?->phone, $motherPhone);
        $this->recordChange($changes, 'mother.secondaryPhone', $existingMother?->phone_secondary, $motherSecondary);

        $motherChanged = $existingMother === null
            || $existingMother->name !== $motherName
            || $existingMother->phone !== $motherPhone
            || $existingMother->phone_secondary !== $motherSecondary;
        $quantityChanged = $milk === null
            || (int) $milk->milk_millilitres !== $nextMillilitres;

        if (! $motherChanged && ! $quantityChanged) {
            return;
        }

        $motherParty = $existingMother;
        if ($motherChanged) {
            $motherParty = Party::query()->create([
                'name' => $motherName,
                'phone' => $motherPhone,
                'phone_secondary' => $motherSecondary,
            ]);
        }

        if ($milk === null) {
            $milk = MilkJobDetail::query()->create([
                'delivery_request_id' => $request->id,
                'milk_millilitres' => $nextMillilitres,
                'mother_party_id' => $motherParty->id,
            ]);
            $request->setRelation('milkDetail', $milk->setRelation('motherParty', $motherParty));

            return;
        }

        $milk->milk_millilitres = $nextMillilitres;
        $milk->mother_party_id = $motherParty->id;
        $milk->save();
        $milk->setRelation('motherParty', $motherParty);
        $request->setRelation('milkDetail', $milk);
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function clearMilkDetail(DeliveryRequest $request, array &$changes): void
    {
        $milk = $request->milkDetail;
        if ($milk === null) {
            return;
        }

        $this->recordChange($changes, 'milkMillilitres', $milk->milk_millilitres, null);
        $this->recordChange($changes, 'mother.name', $milk->motherParty?->name, null);
        $this->recordChange($changes, 'mother.phone', $milk->motherParty?->phone, null);
        $this->recordChange($changes, 'mother.secondaryPhone', $milk->motherParty?->phone_secondary, null);
        $this->recordChange($changes, 'isBereavement', $request->is_bereavement, false);

        $milk->delete();
        $request->unsetRelation('milkDetail');
        $request->is_bereavement = false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyStops(
        DeliveryRequest $request,
        ?DeliveryLeg $targetLeg,
        array $payload,
        array &$changes,
    ): void {
        $collection = is_array($payload['collection'] ?? null) ? $payload['collection'] : null;
        $delivery = is_array($payload['delivery'] ?? null) ? $payload['delivery'] : null;

        if ($collection === null && $delivery === null) {
            return;
        }

        [$collectionLeg, $deliveryLeg] = $this->resolveStopLegs($request, $targetLeg);

        if ($collection !== null) {
            if ($targetLeg === null && $request->isRelay() && array_key_exists('collectionRecord', $collection)) {
                throw ValidationException::withMessages([
                    'collection.collectionRecord' => [
                        'Correct a collection record on the leg that recorded it, not the relay parent.',
                    ],
                ]);
            }
            $this->applyCollectionStop($request, $collectionLeg, $collection, $changes);
        }

        if ($delivery !== null) {
            if ($targetLeg === null && $request->isRelay() && array_key_exists('deliveryRecord', $delivery)) {
                throw ValidationException::withMessages([
                    'delivery.deliveryRecord' => [
                        'Correct a delivery record on the leg that recorded it, not the relay parent.',
                    ],
                ]);
            }
            $this->applyDeliveryStop($request, $deliveryLeg, $delivery, $changes);
        }
    }

    /**
     * @return array{0: DeliveryLeg, 1: DeliveryLeg}
     */
    private function resolveStopLegs(DeliveryRequest $request, ?DeliveryLeg $targetLeg): array
    {
        if ($targetLeg !== null) {
            return [$targetLeg, $targetLeg];
        }

        [$first, $last] = $request->endpointLegs();
        if ($first === null || $last === null) {
            throw ValidationException::withMessages([
                'job' => ['This job has no journey legs to edit.'],
            ]);
        }

        return [$first, $last];
    }

    /**
     * @param  array<string, mixed>  $stop
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyCollectionStop(
        DeliveryRequest $request,
        DeliveryLeg $leg,
        array $stop,
        array &$changes,
    ): void {
        if ($this->touchesLocation($stop)) {
            $place = $this->resolveExactPlace($stop);
            $previous = $this->placeSnapshot($leg->collectionPlace);
            $next = $this->placeSnapshot($place);
            $this->recordChange($changes, 'collection.location', $previous, $next);
            $leg->collection_place_id = $place->id;
            $leg->setRelation('collectionPlace', $place);
            $this->alignHandoverFromCollection($request, $leg, $place);
        }

        if (array_key_exists('notes', $stop)) {
            $notes = $this->normaliseOptionalText($stop['notes']);
            $this->recordChange($changes, 'collection.notes', $leg->collection_notes, $notes);
            $leg->collection_notes = $notes;
        }

        if (array_key_exists('estimatedCollectionAt', $stop)) {
            $next = $this->parseTimestamp($stop['estimatedCollectionAt']);
            $this->recordChange(
                $changes,
                'estimatedCollectionAt',
                $this->iso($leg->estimated_collection_at),
                $this->iso($next),
            );
            if (! $this->sameInstant($leg->estimated_collection_at, $next)) {
                $leg->estimated_collection_at = $next;
            }
        }

        if (array_key_exists('bloodBikeGroupId', $stop)) {
            app(BloodBikeGroupHandoffSync::class)->sync(
                $request,
                BloodBikeGroupHandoffEnd::Collection,
                $stop['bloodBikeGroupId'],
                $changes,
            );
        }

        if (! array_key_exists('collectionRecord', $stop)) {
            return;
        }

        $this->applyCollectionRecord($request, $leg, $stop['collectionRecord'], $changes);
    }

    /**
     * @param  array<string, mixed>  $stop
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyDeliveryStop(
        DeliveryRequest $request,
        DeliveryLeg $leg,
        array $stop,
        array &$changes,
    ): void {
        if ($this->touchesLocation($stop)) {
            $place = $this->resolveExactPlace($stop);
            $previous = $this->placeSnapshot($leg->deliveryPlace);
            $next = $this->placeSnapshot($place);
            $this->recordChange($changes, 'delivery.location', $previous, $next);
            $leg->delivery_place_id = $place->id;
            $leg->setRelation('deliveryPlace', $place);
            $this->alignHandoverFromDelivery($request, $leg, $place);
        }

        if (array_key_exists('notes', $stop)) {
            $notes = $this->normaliseOptionalText($stop['notes']);
            $this->recordChange($changes, 'delivery.notes', $leg->delivery_notes, $notes);
            $leg->delivery_notes = $notes;
        }

        if (array_key_exists('estimatedDeliveryAt', $stop)) {
            $next = $this->parseTimestamp($stop['estimatedDeliveryAt']);
            $this->recordChange(
                $changes,
                'estimatedDeliveryAt',
                $this->iso($leg->estimated_delivery_at),
                $this->iso($next),
            );
            if (! $this->sameInstant($leg->estimated_delivery_at, $next)) {
                $leg->estimated_delivery_at = $next;
            }
        }

        if (array_key_exists('bloodBikeGroupId', $stop)) {
            app(BloodBikeGroupHandoffSync::class)->sync(
                $request,
                BloodBikeGroupHandoffEnd::Delivery,
                $stop['bloodBikeGroupId'],
                $changes,
            );
        }

        if (! array_key_exists('deliveryRecord', $stop)) {
            return;
        }

        $this->applyDeliveryRecord($leg, $stop['deliveryRecord'], $changes);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyCollectionRecord(
        DeliveryRequest $request,
        DeliveryLeg $leg,
        mixed $record,
        array &$changes,
    ): void {
        if ($leg->collected_at === null) {
            throw ValidationException::withMessages([
                'collection.collectionRecord' => ['This job has no collection record to correct.'],
            ]);
        }

        if (! is_array($record)) {
            throw ValidationException::withMessages([
                'collection.collectionRecord' => ['Send the collection record fields to correct.'],
            ]);
        }

        $confirmed = (bool) $record['contentsConfirmed'];
        $receipt = trim((string) $record['receiptNumber']);
        $collectedAt = array_key_exists('collectedAt', $record)
            ? ($this->parseTimestamp($record['collectedAt']) ?? $leg->collected_at)
            : $leg->collected_at;

        $this->recordChange($changes, 'collectionRecord.contentsConfirmed', $leg->contents_confirmed, $confirmed);
        $this->recordChange($changes, 'collectionRecord.receiptNumber', $leg->receipt_number, $receipt);
        $this->recordChange(
            $changes,
            'collectionRecord.collectedAt',
            $this->iso($leg->collected_at),
            $this->iso($collectedAt),
        );

        $leg->contents_confirmed = $confirmed;
        $leg->receipt_number = $receipt;
        $leg->collected_at = $collectedAt;

        $this->applyMilkTagNumberCorrection($request, $record, $changes);
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyMilkTagNumberCorrection(
        DeliveryRequest $request,
        array $record,
        array &$changes,
    ): void {
        if ($request->job_type !== JobType::Milk) {
            return;
        }

        if (! array_key_exists('tagNumber', $record)) {
            return;
        }

        $milk = $request->milkDetail;
        if ($milk === null) {
            throw ValidationException::withMessages([
                'collection.collectionRecord.tagNumber' => ['Enter the milk tracker tag number.'],
            ]);
        }

        $tag = trim((string) $record['tagNumber']);
        if ($tag === '') {
            throw ValidationException::withMessages([
                'collection.collectionRecord.tagNumber' => ['Enter the milk tracker tag number.'],
            ]);
        }

        $this->recordChange($changes, 'collectionRecord.tagNumber', $milk->tag_number, $tag);
        $milk->tag_number = $tag;
        $milk->save();
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function applyDeliveryRecord(DeliveryLeg $leg, mixed $record, array &$changes): void
    {
        if ($leg->delivered_at === null) {
            throw ValidationException::withMessages([
                'delivery.deliveryRecord' => ['This job has no delivery record to correct.'],
            ]);
        }

        if (! is_array($record)) {
            throw ValidationException::withMessages([
                'delivery.deliveryRecord' => ['Send the delivery record fields to correct.'],
            ]);
        }

        $noRecipient = (bool) ($record['noRecipient'] ?? false);
        $recipient = $noRecipient ? null : trim((string) ($record['recipient'] ?? ''));
        if (! $noRecipient && $recipient === '') {
            throw ValidationException::withMessages([
                'delivery.deliveryRecord.recipient' => ['Enter who received the delivery, or mark no recipient.'],
            ]);
        }

        $deliveredAt = array_key_exists('deliveredAt', $record)
            ? ($this->parseTimestamp($record['deliveredAt']) ?? $leg->delivered_at)
            : $leg->delivered_at;

        $this->recordChange($changes, 'deliveryRecord.noRecipient', $leg->no_recipient, $noRecipient);
        $this->recordChange(
            $changes,
            'deliveryRecord.recipient',
            $leg->no_recipient ? null : $leg->recipient,
            $recipient,
        );
        $this->recordChange(
            $changes,
            'deliveryRecord.deliveredAt',
            $this->iso($leg->delivered_at),
            $this->iso($deliveredAt),
        );

        $leg->no_recipient = $noRecipient;
        $leg->recipient = $recipient;
        $leg->delivered_at = $deliveredAt;
    }

    private function alignHandoverFromCollection(DeliveryRequest $request, DeliveryLeg $leg, Place $place): void
    {
        if (! $request->isRelay() || $leg->leg_number <= 1) {
            return;
        }

        $previous = $request->legs->firstWhere('leg_number', $leg->leg_number - 1);
        if ($previous === null) {
            return;
        }

        $previous->delivery_place_id = $place->id;
        $previous->setRelation('deliveryPlace', $place);
    }

    private function alignHandoverFromDelivery(DeliveryRequest $request, DeliveryLeg $leg, Place $place): void
    {
        if (! $request->isRelay()) {
            return;
        }

        $next = $request->legs->firstWhere('leg_number', $leg->leg_number + 1);
        if ($next === null) {
            return;
        }

        $next->collection_place_id = $place->id;
        $next->setRelation('collectionPlace', $place);
    }

    /**
     * Reuse an exact place snapshot; otherwise insert a new row with the same
     * Google Places id so unrelated jobs keep their previous snapshot.
     *
     * @param  array<string, mixed>  $location
     */
    private function resolveExactPlace(array $location): Place
    {
        $externalId = (string) $location['placeId'];
        $address = (string) $location['address'];
        $postcode = $location['postcode'] ?? null;
        $latitude = (float) $location['latitude'];
        $longitude = (float) $location['longitude'];

        $what3words = $location['what3words'] ?? null;

        $query = Place::query()
            ->where('external_id', $externalId)
            ->where('address', $address)
            ->where('latitude', $latitude)
            ->where('longitude', $longitude);

        if ($what3words === null) {
            $query->whereNull('what3words');
        }

        if ($what3words !== null) {
            $query->where('what3words', $what3words);
        }

        if ($postcode === null) {
            $query->whereNull('postcode');
        }

        if ($postcode !== null) {
            $query->where('postcode', $postcode);
        }

        $existing = $query->first();
        if ($existing !== null) {
            return $existing;
        }

        return Place::query()->create([
            'external_id' => $externalId,
            'address' => $address,
            'postcode' => $postcode,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'what3words' => $location['what3words'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $stop
     */
    private function touchesLocation(array $stop): bool
    {
        foreach (['placeId', 'address', 'postcode', 'latitude', 'longitude'] as $key) {
            if (array_key_exists($key, $stop)) {
                return true;
            }
        }

        return false;
    }

    private function assertResultingState(DeliveryRequest $request): void
    {
        if ($request->job_type === JobType::Standard) {
            if (MilkContents::isMilkName($request->content_label_snapshot)) {
                if ($request->milkDetail === null) {
                    throw ValidationException::withMessages([
                        'jobDetails.milkMillilitres' => ['Enter how much milk is being moved.'],
                    ]);
                }

                if ($request->milkDetail->mother_party_id !== null || $request->milkDetail->is_bereavement) {
                    throw ValidationException::withMessages([
                        'jobDetails.jobType' => ['A standard job cannot keep mother or bereavement details.'],
                    ]);
                }

                return;
            }

            if ($request->milkDetail !== null) {
                throw ValidationException::withMessages([
                    'jobDetails.jobType' => ['A standard job cannot keep milk details.'],
                ]);
            }

            return;
        }

        if ($request->milkDetail === null) {
            throw ValidationException::withMessages([
                'jobDetails.milkMillilitres' => ['Enter how much milk is being moved.'],
            ]);
        }

        $mother = $request->milkDetail->motherParty;
        if ($mother === null || $mother->name === '' || $mother->phone === '') {
            throw ValidationException::withMessages([
                'jobDetails.mother' => ["Enter the mother's name and telephone."],
            ]);
        }
    }

    private function assertJourneyOrdering(DeliveryRequest $request): void
    {
        foreach ($request->legs as $leg) {
            if (
                $leg->estimated_collection_at !== null
                && $leg->estimated_delivery_at !== null
                && $leg->estimated_collection_at->gt($leg->estimated_delivery_at)
            ) {
                throw ValidationException::withMessages([
                    'collection.estimatedCollectionAt' => [
                        'Estimated collection must be at or before estimated delivery.',
                    ],
                ]);
            }

            if (
                $leg->collected_at !== null
                && $leg->delivered_at !== null
                && $leg->collected_at->gt($leg->delivered_at)
            ) {
                throw ValidationException::withMessages([
                    'collection.collectionRecord.collectedAt' => [
                        'Actual collection must be at or before actual delivery.',
                    ],
                ]);
            }
        }
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function assertCorrectionReason(?string $reason, array $changes): void
    {
        $needsReason = false;
        foreach ($changes as $change) {
            if (! in_array($change['field'], self::CORRECTION_FIELDS, true)) {
                continue;
            }
            $needsReason = true;
            break;
        }

        if (! $needsReason) {
            return;
        }

        $trimmed = $this->normaliseOptionalText($reason);
        if ($trimmed !== null) {
            return;
        }

        throw ValidationException::withMessages([
            'correctionReason' => ['Explain why this recorded collection or delivery value is being corrected.'],
        ]);
    }

    private function assertFutureMilkCollection(CarbonInterface $at): void
    {
        $rule = new FutureMilkCollection;
        $validator = Validator::make(
            ['scheduledCollectionAt' => $at->toIso8601String()],
            ['scheduledCollectionAt' => [$rule]],
        );

        if ($validator->fails()) {
            throw ValidationException::withMessages($validator->errors()->toArray());
        }
    }

    private function isCompleted(DeliveryRequest $request): bool
    {
        return $request->status === JobStatus::Delivered
            || $request->status === JobStatus::Cancelled;
    }

    /**
     * @param  list<array{field: string, previous: mixed, next: mixed}>  $changes
     */
    private function recordChange(array &$changes, string $field, mixed $previous, mixed $next): void
    {
        if ($this->valuesEqual($previous, $next)) {
            return;
        }

        $changes[] = [
            'field' => $field,
            'previous' => $previous,
            'next' => $next,
        ];
    }

    private function valuesEqual(mixed $left, mixed $right): bool
    {
        if (is_float($left) || is_float($right)) {
            return abs((float) $left - (float) $right) < 0.00001;
        }

        return $left === $right;
    }

    private function sameInstant(?CarbonInterface $left, ?CarbonInterface $right): bool
    {
        if ($left === null && $right === null) {
            return true;
        }

        if ($left === null || $right === null) {
            return false;
        }

        return $left->equalTo($right);
    }

    private function parseTimestamp(mixed $value): ?CarbonInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->utc();
    }

    private function iso(?CarbonInterface $value): ?string
    {
        return $value?->toIso8601String();
    }

    /**
     * @return array{name: ?string, phone: ?string, organisation?: ?string, secondaryPhone?: ?string}|null
     */
    private function partySnapshot(?Party $party): ?array
    {
        if ($party === null) {
            return null;
        }

        return [
            'name' => $party->name,
            'phone' => $party->phone,
            'organisation' => $party->organisation,
            'secondaryPhone' => $party->phone_secondary,
        ];
    }

    /**
     * @return array{placeId: ?string, address: ?string, postcode: ?string, latitude: ?float, longitude: ?float, what3words: ?string}|null
     */
    private function placeSnapshot(?Place $place): ?array
    {
        if ($place === null) {
            return null;
        }

        return [
            'placeId' => $place->external_id,
            'address' => $place->address,
            'postcode' => $place->postcode,
            'latitude' => $place->latitude,
            'longitude' => $place->longitude,
            'what3words' => $place->what3words,
        ];
    }

    private function normaliseOptionalText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        return $trimmed;
    }
}
