<?php

namespace App\Http\Requests;

use App\Enums\JobType;
use App\Models\DeliveryLeg;
use App\Models\DeliveryRequest;
use App\Rules\ActiveServiceAreaCode;
use App\Rules\UkPhoneNumber;
use App\Services\Jobs\DeliveryJobService;
use App\Support\MilkContents;
use App\Support\MotherContact;
use App\Support\OtherContents;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDeliveryJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $payload = [];

        if ($this->exists('revision')) {
            $payload['revision'] = $this->input('revision');
        }

        if ($this->exists('correctionReason') || $this->exists('correction_reason')) {
            $payload['correctionReason'] = $this->input('correctionReason', $this->input('correction_reason'));
        }

        if ($this->exists('jobDetails') || $this->exists('job_details')) {
            $payload['jobDetails'] = $this->normaliseJobDetails(
                $this->arrayOrNull($this->input('jobDetails', $this->input('job_details'))),
            );
        }

        if ($this->exists('collection')) {
            $payload['collection'] = $this->normaliseStop(
                $this->arrayOrNull($this->input('collection')),
                'collectionRecord',
                'collection_record',
            );
        }

        if ($this->exists('delivery')) {
            $payload['delivery'] = $this->normaliseStop(
                $this->arrayOrNull($this->input('delivery')),
                'deliveryRecord',
                'delivery_record',
            );
        }

        if ($this->exists('plannedRiderId') || $this->exists('planned_rider_id')) {
            $payload['plannedRiderId'] = $this->normalisePlannedRiderId(
                $this->input('plannedRiderId', $this->input('planned_rider_id')),
            );
        }

        if ($payload !== []) {
            $this->merge($payload);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $job = $this->resolvedJob();
        $request = $job instanceof DeliveryRequest ? $job : $job->request;
        $effectiveType = $this->effectiveJobType($request);

        $rules = [
            'revision' => ['required', 'string', 'max:128'],
            'correctionReason' => ['nullable', 'string', 'max:1000'],
            'jobDetails' => ['sometimes', 'array'],
            'collection' => ['sometimes', 'array'],
            'delivery' => ['sometimes', 'array'],
            'plannedRiderId' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];

        if ($this->exists('jobDetails')) {
            $rules = [...$rules, ...$this->jobDetailsRules($effectiveType)];
        }

        if ($this->exists('collection')) {
            $rules = [...$rules, ...$this->stopRules('collection')];
            $rules = [...$rules, ...$this->collectionRecordRules()];
        }

        if ($this->exists('delivery')) {
            $rules = [...$rules, ...$this->stopRules('delivery')];
            $rules = [...$rules, ...$this->deliveryRecordRules()];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (
                ! $this->exists('jobDetails')
                && ! $this->exists('collection')
                && ! $this->exists('delivery')
                && ! $this->exists('plannedRiderId')
            ) {
                $validator->errors()->add('job', 'Send at least one editable group.');
            }

            $details = $this->arrayOrNull($this->input('jobDetails')) ?? [];
            $contents = is_string($details['contents'] ?? null)
                ? $details['contents']
                : (string) ($this->currentContents() ?? '');
            if (array_key_exists('jobType', $details) || array_key_exists('contents', $details)) {
                $job = $this->resolvedJob();
                $request = $job instanceof DeliveryRequest ? $job : $job->request;
                $effectiveType = $this->effectiveJobType($request);

                if ($effectiveType === JobType::Milk->value && ! MilkContents::isMilkName($contents)) {
                    $validator->errors()->add('jobDetails.contents', 'A milk job must have Milk contents.');
                }
                if ($effectiveType !== JobType::Milk->value && MilkContents::isMilkName($contents)) {
                    $validator->errors()->add('jobDetails.contents', MilkContents::STANDARD_JOB_MESSAGE);
                }
            }
            $other = array_key_exists('otherContents', $details)
                ? OtherContents::normalise($details['otherContents'])
                : OtherContents::normalise($this->currentOtherContents());
            if (OtherContents::isOtherName($contents) && $other === null) {
                $validator->errors()->add('jobDetails.otherContents', 'Describe the other contents.');
            }
            if (! OtherContents::isOtherName($contents) && array_key_exists('otherContents', $details) && $other !== null) {
                $validator->errors()->add(
                    'jobDetails.otherContents',
                    'A description is only for the Other contents entry.',
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'revision.required' => 'Send the job revision from the last load.',
            'plannedRiderId.integer' => 'Choose a rider from the directory.',
            'plannedRiderId.min' => 'Choose a rider from the directory.',
            'jobDetails.otherContents.max' => 'Description must be 500 characters or fewer.',
            'contents.exists' => 'Choose the contents from the list.',
            'jobDetails.milkMillilitres.prohibited' => 'Milk quantity can only be recorded for milk jobs.',
            'jobDetails.isBereavement.declined' => 'Bereavement can only be recorded for milk jobs.',
            'jobDetails.mother.prohibited' => "A mother's contact can only be recorded for milk jobs.",
            'collection.collectionRecord.tagNumber.required' => 'Enter the milk tracker tag number.',
            'collection.collectionRecord.tagNumber.prohibited' => 'Tag number can only be recorded for milk jobs.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jobDetailsRules(string $effectiveType): array
    {
        $details = $this->arrayOrNull($this->input('jobDetails')) ?? [];
        $has = static fn (string $key): bool => array_key_exists($key, $details);

        $rules = [];

        if ($has('jobType')) {
            $rules['jobDetails.jobType'] = ['required', Rule::enum(JobType::class)];
        }

        if ($has('milkMillilitres')) {
            $rules['jobDetails.milkMillilitres'] = [
                Rule::prohibitedIf($effectiveType !== JobType::Milk->value),
                'nullable',
                'integer',
                'gt:0',
                'max:'.JobType::MAX_MILK_MILLILITRES,
            ];
        }

        if ($has('isBereavement')) {
            $rules['jobDetails.isBereavement'] = $effectiveType === JobType::Milk->value
                ? ['boolean']
                : ['boolean', 'declined'];
        }

        if ($has('sender')) {
            $rules['jobDetails.sender'] = ['required', 'array'];
            $rules['jobDetails.sender.name'] = ['required', 'string', 'max:255'];
            $rules['jobDetails.sender.phone'] = ['required', 'string', 'max:50', new UkPhoneNumber];
            $rules['jobDetails.sender.organisation'] = ['nullable', 'string', 'max:255'];
        }

        if ($has('mother')) {
            $rules['jobDetails.mother'] = [
                Rule::prohibitedIf($effectiveType !== JobType::Milk->value),
                'nullable',
                'array',
            ];
            $rules['jobDetails.mother.name'] = ['nullable', 'string', 'max:255'];
            $rules['jobDetails.mother.phone'] = ['nullable', 'string', 'max:50', new UkPhoneNumber];
            $rules['jobDetails.mother.secondaryPhone'] = ['nullable', 'string', 'max:50', new UkPhoneNumber];
        }

        if ($has('otherContents')) {
            $rules['jobDetails.otherContents'] = ['nullable', 'string', 'max:500'];
        }

        if ($has('contents')) {
            $current = $this->currentContents();
            $incoming = $details['contents'] ?? null;
            $unchanged = is_string($incoming) && is_string($current) && $incoming === $current;

            $rules['jobDetails.contents'] = $unchanged
                ? ['required', 'string', 'max:2000']
                : [
                    'required',
                    'string',
                    'max:2000',
                    Rule::exists('job_content_types', 'name')->where('active', true),
                ];
        }

        if ($has('serviceAreas')) {
            $rules['jobDetails.serviceAreas'] = ['required', 'array', 'min:1'];
            $rules['jobDetails.serviceAreas.*'] = ['required', 'string', 'max:16', new ActiveServiceAreaCode];
        }

        if ($has('scheduledCollectionAt')) {
            // Future-date for milk is enforced in the service only when the value changes.
            $rules['jobDetails.scheduledCollectionAt'] = ['nullable', 'string', 'date'];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function stopRules(string $group): array
    {
        $stop = $this->arrayOrNull($this->input($group)) ?? [];
        $has = static fn (string $key): bool => array_key_exists($key, $stop);
        $locationKeys = ['placeId', 'address', 'postcode', 'latitude', 'longitude'];
        $touchesLocation = false;
        foreach ($locationKeys as $key) {
            if (! $has($key)) {
                continue;
            }
            $touchesLocation = true;
            break;
        }

        $rules = [];

        if ($touchesLocation) {
            $rules["{$group}.placeId"] = ['required', 'string', 'max:255'];
            $rules["{$group}.address"] = ['required', 'string', 'max:500'];
            $rules["{$group}.postcode"] = ['nullable', 'string', 'max:10'];
            $rules["{$group}.latitude"] = ['required', 'numeric', 'between:-90,90'];
            $rules["{$group}.longitude"] = ['required', 'numeric', 'between:-180,180'];
        }

        if ($has('notes')) {
            $rules["{$group}.notes"] = ['nullable', 'string', 'max:500'];
        }

        $estimateKey = $group === 'collection' ? 'estimatedCollectionAt' : 'estimatedDeliveryAt';
        if ($has($estimateKey)) {
            $rules["{$group}.{$estimateKey}"] = ['nullable', 'date'];
        }

        if ($has('bloodBikeGroupId') || $has('blood_bike_group_id')) {
            $rules["{$group}.bloodBikeGroupId"] = [
                'nullable',
                'uuid',
                Rule::exists('blood_bike_groups', 'id')->where('active', true),
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function collectionRecordRules(): array
    {
        $stop = $this->arrayOrNull($this->input('collection')) ?? [];
        if (! array_key_exists('collectionRecord', $stop)) {
            return [];
        }

        $job = $this->resolvedJob();
        $request = $job instanceof DeliveryRequest ? $job : $job->request;
        $isMilk = $this->effectiveJobType($request) === JobType::Milk->value;

        return [
            'collection.collectionRecord' => ['required', 'array'],
            'collection.collectionRecord.contentsConfirmed' => ['required', 'boolean'],
            'collection.collectionRecord.receiptNumber' => ['required', 'string', 'max:255'],
            'collection.collectionRecord.collectedAt' => ['nullable', 'date'],
            'collection.collectionRecord.tagNumber' => [
                Rule::requiredIf($isMilk),
                Rule::prohibitedIf(! $isMilk),
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliveryRecordRules(): array
    {
        $stop = $this->arrayOrNull($this->input('delivery')) ?? [];
        if (! array_key_exists('deliveryRecord', $stop)) {
            return [];
        }

        $record = is_array($stop['deliveryRecord'] ?? null) ? $stop['deliveryRecord'] : [];
        $noRecipient = ($record['noRecipient'] ?? false) === true;

        return [
            'delivery.deliveryRecord' => ['required', 'array'],
            'delivery.deliveryRecord.noRecipient' => ['boolean'],
            'delivery.deliveryRecord.recipient' => $noRecipient
                ? ['nullable']
                : ['required', 'string', 'max:255'],
            'delivery.deliveryRecord.deliveredAt' => ['nullable', 'date'],
        ];
    }

    private function resolvedJob(): DeliveryRequest|DeliveryLeg
    {
        /** @var string $jobId */
        $jobId = $this->route('job');

        return app(DeliveryJobService::class)->resolve($jobId);
    }

    private function currentContents(): ?string
    {
        $job = $this->resolvedJob();
        if ($job instanceof DeliveryRequest) {
            return $job->content_label_snapshot;
        }

        return $job->request?->content_label_snapshot;
    }

    private function currentOtherContents(): ?string
    {
        $job = $this->resolvedJob();
        if ($job instanceof DeliveryRequest) {
            return $job->other_contents;
        }

        return $job->request?->other_contents;
    }

    private function effectiveJobType(?DeliveryRequest $request): string
    {
        $details = $this->arrayOrNull($this->input('jobDetails')) ?? [];
        if (isset($details['jobType']) && is_string($details['jobType'])) {
            return $details['jobType'];
        }

        return $request?->job_type->value ?? JobType::Standard->value;
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @return array<string, mixed>|null
     */
    private function normaliseJobDetails(?array $details): ?array
    {
        if ($details === null) {
            return null;
        }

        $normalised = $details;

        if (array_key_exists('jobType', $details)) {
            $normalised['jobType'] = $this->normaliseJobType($details['jobType']);
        }

        if (array_key_exists('isBereavement', $details)) {
            $normalised['isBereavement'] = $this->normaliseBoolean($details['isBereavement']);
        }

        if (array_key_exists('sender', $details) && is_array($details['sender'])) {
            $normalised['sender'] = [
                'name' => $details['sender']['name'] ?? null,
                'phone' => UkPhoneNumber::forStorage(
                    $details['sender']['phone']
                    ?? $details['sender']['contactNumber']
                    ?? $details['sender']['contact_number']
                    ?? null
                ),
                'organisation' => $details['sender']['organisation']
                    ?? $details['sender']['organization']
                    ?? null,
            ];
        }

        if (array_key_exists('mother', $details)) {
            $mother = $details['mother'];
            if (is_array($mother)) {
                $normalised['mother'] = MotherContact::nullIfBlank([
                    'name' => $mother['name'] ?? null,
                    'phone' => UkPhoneNumber::forStorage($mother['phone'] ?? null),
                    'secondaryPhone' => UkPhoneNumber::forStorage($mother['secondaryPhone'] ?? $mother['secondary_phone'] ?? null),
                ]);
            }
        }

        if (array_key_exists('serviceAreas', $details) || array_key_exists('service_areas', $details)) {
            $areas = $details['serviceAreas'] ?? $details['service_areas'] ?? null;
            if (is_array($areas)) {
                $normalised['serviceAreas'] = array_map(
                    static fn (mixed $area): mixed => is_string($area) ? strtoupper(trim($area)) : $area,
                    $areas,
                );
            }
        }

        if (array_key_exists('otherContents', $details) || array_key_exists('other_contents', $details)) {
            $value = array_key_exists('otherContents', $details)
                ? $details['otherContents']
                : $details['other_contents'];
            $normalised['otherContents'] = OtherContents::normalise($value);
        }

        if (array_key_exists('scheduledCollectionAt', $details) || array_key_exists('scheduled_collection_at', $details)) {
            $value = array_key_exists('scheduledCollectionAt', $details)
                ? $details['scheduledCollectionAt']
                : $details['scheduled_collection_at'];
            $normalised['scheduledCollectionAt'] = $this->normaliseEstimate($value);
        }

        return $normalised;
    }

    /**
     * @param  array<string, mixed>|null  $stop
     * @return array<string, mixed>|null
     */
    private function normaliseStop(?array $stop, string $recordKey, string $recordSnake): ?array
    {
        if ($stop === null) {
            return null;
        }

        $normalised = $stop;

        if (array_key_exists('placeId', $stop) || array_key_exists('place_id', $stop)) {
            $normalised['placeId'] = $stop['placeId'] ?? $stop['place_id'] ?? null;
        }

        $estimateCamel = str_starts_with($recordKey, 'collection')
            ? 'estimatedCollectionAt'
            : 'estimatedDeliveryAt';
        $estimateSnake = str_starts_with($recordKey, 'collection')
            ? 'estimated_collection_at'
            : 'estimated_delivery_at';

        if (array_key_exists($estimateCamel, $stop) || array_key_exists($estimateSnake, $stop)) {
            $estimate = array_key_exists($estimateCamel, $stop)
                ? $stop[$estimateCamel]
                : $stop[$estimateSnake];
            $normalised[$estimateCamel] = $this->normaliseEstimate($estimate);
        }

        if (array_key_exists($recordKey, $stop) || array_key_exists($recordSnake, $stop)) {
            $record = array_key_exists($recordKey, $stop)
                ? $stop[$recordKey]
                : $stop[$recordSnake];
            if (is_array($record)) {
                $normalised[$recordKey] = $this->normaliseRecord($record, $recordKey);
            }
        }

        if (array_key_exists('bloodBikeGroupId', $stop)
            || array_key_exists('blood_bike_group_id', $stop)
        ) {
            $groupId = $stop['bloodBikeGroupId'] ?? $stop['blood_bike_group_id'];
            $normalised['bloodBikeGroupId'] = is_string($groupId) && trim($groupId) !== ''
                ? trim($groupId)
                : null;
        }

        return $normalised;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private function normaliseRecord(array $record, string $recordKey): array
    {
        if ($recordKey === 'collectionRecord') {
            return [
                'contentsConfirmed' => $this->normaliseBoolean(
                    $record['contentsConfirmed'] ?? $record['contents_confirmed'] ?? null,
                ),
                'receiptNumber' => $record['receiptNumber'] ?? $record['receipt_number'] ?? null,
                'collectedAt' => $this->normaliseEstimate(
                    $record['collectedAt'] ?? $record['collected_at'] ?? null,
                ),
                'tagNumber' => $record['tagNumber'] ?? $record['tag_number'] ?? null,
            ];
        }

        $noRecipient = $this->normaliseBoolean(
            $record['noRecipient'] ?? $record['no_recipient'] ?? false,
        );

        return [
            'noRecipient' => $noRecipient,
            'recipient' => $record['recipient'] ?? null,
            'deliveredAt' => $this->normaliseEstimate(
                $record['deliveredAt'] ?? $record['delivered_at'] ?? null,
            ),
        ];
    }

    private function normaliseJobType(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = strtolower(trim($value));

        return match ($trimmed) {
            'milk' => JobType::Milk->value,
            'standard' => JobType::Standard->value,
            default => $value,
        };
    }

    private function normaliseBoolean(mixed $value): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $value;
    }

    private function normaliseEstimate(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function normalisePlannedRiderId(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return $value;
    }

    private function arrayOrNull(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }

        return null;
    }
}
