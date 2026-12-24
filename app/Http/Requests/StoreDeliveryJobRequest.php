<?php

namespace App\Http\Requests;

use App\Enums\JobType;
use App\Rules\ActiveServiceAreaCode;
use App\Rules\FutureMilkCollection;
use App\Rules\UkPhoneNumber;
use App\Support\MilkContents;
use App\Support\MotherContact;
use App\Support\OtherContents;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Throwable;

class StoreDeliveryJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $serviceAreas = $this->input('serviceAreas', $this->input('service_areas'));
        if (is_array($serviceAreas)) {
            $serviceAreas = array_map(
                static fn (mixed $area): mixed => is_string($area) ? strtoupper(trim($area)) : $area,
                $serviceAreas,
            );
        }

        $this->merge([
            'jobType' => $this->normaliseJobType($this->input('jobType')),
            'isBereavement' => $this->normaliseBereavement($this->input('isBereavement')),
            'sender' => $this->normaliseSender($this->arrayInput('sender')),
            'mother' => $this->normaliseMother($this->input('mother')),
            'collection' => $this->normaliseLocation($this->arrayInput('collection')),
            'delivery' => $this->normaliseLocation($this->arrayInput('delivery')),
            'contents' => $this->input('contents'),
            'serviceAreas' => $serviceAreas,
            'estimatedCollectionAt' => $this->normaliseEstimate($this->input('estimatedCollectionAt')),
            'estimatedDeliveryAt' => $this->normaliseEstimate($this->input('estimatedDeliveryAt')),
            'scheduledCollectionAt' => $this->normaliseEstimate($this->input('scheduledCollectionAt')),
            'plannedRiderId' => $this->normalisePlannedRiderId(
                $this->input('plannedRiderId', $this->input('planned_rider_id')),
            ),
            'otherContents' => OtherContents::normalise(
                $this->input('otherContents', $this->input('other_contents')),
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $jobType = $this->input('jobType');
        $isMilk = $jobType === JobType::Milk->value;
        $hasMother = is_array($this->input('mother'));

        return [
            'jobType' => ['required', Rule::enum(JobType::class)],
            'milkMillilitres' => [
                Rule::requiredIf($isMilk),
                Rule::prohibitedIf(! $isMilk),
                'nullable',
                'integer',
                'gt:0',
                'max:'.JobType::MAX_MILK_MILLILITRES,
            ],
            // Only a milk job with a mother can be a bereavement; otherwise the flag may only be false.
            'isBereavement' => $isMilk && $hasMother
                ? ['boolean']
                : ['boolean', 'declined'],
            'sender' => ['required', 'array'],
            'sender.name' => ['required', 'string', 'max:255'],
            'sender.phone' => ['required', 'string', 'max:50', new UkPhoneNumber],
            'sender.organisation' => ['nullable', 'string', 'max:255'],
            // Optional on a milk job: hospital-to-hospital and milk-bank transfers have no mother.
            'mother' => [
                Rule::prohibitedIf(! $isMilk),
                'nullable',
                'array',
            ],
            'mother.name' => [Rule::requiredIf($isMilk && $hasMother), 'nullable', 'string', 'max:255'],
            'mother.phone' => [Rule::requiredIf($isMilk && $hasMother), 'nullable', 'string', 'max:50', new UkPhoneNumber],
            'mother.secondaryPhone' => ['nullable', 'string', 'max:50', new UkPhoneNumber],
            'collection' => ['required', 'array'],
            'collection.placeId' => ['required', 'string', 'max:255'],
            'collection.address' => ['required', 'string', 'max:500'],
            'collection.postcode' => ['nullable', 'string', 'max:10'],
            'collection.latitude' => ['required', 'numeric', 'between:-90,90'],
            'collection.longitude' => ['required', 'numeric', 'between:-180,180'],
            'collection.notes' => ['nullable', 'string', 'max:500'],
            'collection.bloodBikeGroupId' => [
                'nullable',
                'uuid',
                Rule::exists('blood_bike_groups', 'id')->where('active', true),
            ],
            'delivery' => ['required', 'array'],
            'delivery.placeId' => ['required', 'string', 'max:255'],
            'delivery.address' => ['required', 'string', 'max:500'],
            'delivery.postcode' => ['nullable', 'string', 'max:10'],
            'delivery.latitude' => ['required', 'numeric', 'between:-90,90'],
            'delivery.longitude' => ['required', 'numeric', 'between:-180,180'],
            'delivery.notes' => ['nullable', 'string', 'max:500'],
            'delivery.bloodBikeGroupId' => [
                'nullable',
                'uuid',
                Rule::exists('blood_bike_groups', 'id')->where('active', true),
            ],
            // The chosen name is stored as text on the job, so later renames or retirements of the entry do not touch it.
            'contents' => [
                'required',
                'string',
                'max:2000',
                Rule::exists('job_content_types', 'name')->where('active', true),
            ],
            'serviceAreas' => ['required', 'array', 'min:1'],
            'serviceAreas.*' => ['required', 'string', 'max:16', new ActiveServiceAreaCode],
            'estimatedCollectionAt' => ['nullable', 'date'],
            'estimatedDeliveryAt' => ['nullable', 'date'],
            // Optional: no value means "today". A milk collection must be arranged for the future; any other job may carry any time.
            'scheduledCollectionAt' => [
                'nullable',
                'string',
                'date',
                ...($jobType === JobType::Milk->value ? [new FutureMilkCollection] : []),
            ],
            'plannedRiderId' => ['nullable', 'integer', 'min:1'],
            'otherContents' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $contents = is_string($this->input('contents')) ? $this->input('contents') : '';
            $jobType = (string) ($this->input('jobType') ?: JobType::Standard->value);
            if ($jobType === JobType::Milk->value && ! MilkContents::isMilkName($contents)) {
                $validator->errors()->add('contents', 'A milk job must have Milk contents.');
            }
            if ($jobType !== JobType::Milk->value && MilkContents::isMilkName($contents)) {
                $validator->errors()->add('contents', MilkContents::STANDARD_JOB_MESSAGE);
            }

            $other = OtherContents::normalise($this->input('otherContents'));
            if (OtherContents::isOtherName($contents) && $other === null) {
                $validator->errors()->add('otherContents', 'Describe the other contents.');
            }
            if (! OtherContents::isOtherName($contents) && $other !== null) {
                $validator->errors()->add(
                    'otherContents',
                    'A description is only for the Other contents entry.',
                );
            }

            $planned = $this->input('plannedRiderId');
            if ($planned === null || $planned === '') {
                return;
            }

            $at = $this->input('scheduledCollectionAt');
            if (! is_string($at) || $at === '' || ! $this->isFutureInstant($at)) {
                $validator->errors()->add(
                    'plannedRiderId',
                    'A planned rider needs a collection time in the future.',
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
            'contents.required' => 'Choose the contents.',
            'contents.exists' => 'Choose the contents from the list.',
            'collection.bloodBikeGroupId.exists' => 'Choose a blood bike group from the list.',
            'delivery.bloodBikeGroupId.exists' => 'Choose a blood bike group from the list.',
            'milkMillilitres.required' => 'Enter how much milk is being collected.',
            'milkMillilitres.prohibited' => 'Milk quantity can only be recorded for milk jobs.',
            'milkMillilitres.integer' => 'Milk quantity must be a whole number of millilitres.',
            'milkMillilitres.gt' => 'Milk quantity must be greater than 0.',
            'milkMillilitres.max' => 'Milk quantity must not be more than '.JobType::MAX_MILK_MILLILITRES.' ml.',
            'isBereavement.declined' => 'Bereavement can only be recorded on a milk job with a mother.',
            'mother.prohibited' => "A mother's contact can only be recorded for milk jobs.",
            'scheduledCollectionAt.date' => 'Enter a valid collection date and time.',
            'plannedRiderId.integer' => 'Choose a rider from the directory.',
            'plannedRiderId.min' => 'Choose a rider from the directory.',
            'otherContents.max' => 'Description must be 500 characters or fewer.',
            'mother.name.required' => "Enter the mother's name.",
            'mother.phone.required' => "Enter the mother's phone number.",
            'collection.placeId.required' => 'Collection location must include a Google Place ID.',
            'collection.address.required' => 'Collection location must include an address.',
            'collection.latitude.required' => 'Collection location must include coordinates.',
            'collection.longitude.required' => 'Collection location must include coordinates.',
            'delivery.placeId.required' => 'Delivery location must include a Google Place ID.',
            'delivery.address.required' => 'Delivery location must include an address.',
            'delivery.latitude.required' => 'Delivery location must include coordinates.',
            'delivery.longitude.required' => 'Delivery location must include coordinates.',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function arrayInput(string $key): mixed
    {
        $value = $this->input($key);
        if (is_array($value)) {
            return $value;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $sender
     * @return array<string, mixed>|null
     */
    private function normaliseSender(?array $sender): ?array
    {
        if ($sender === null) {
            return null;
        }

        return [
            'name' => $sender['name'] ?? null,
            'phone' => UkPhoneNumber::forStorage($sender['phone'] ?? $sender['contactNumber'] ?? $sender['contact_number'] ?? null),
            'organisation' => $sender['organisation'] ?? $sender['organization'] ?? null,
        ];
    }

    /**
     * A non-array value is left alone so the `array` rule rejects it.
     */
    private function normaliseMother(mixed $mother): mixed
    {
        if (! is_array($mother)) {
            return $mother;
        }

        return MotherContact::nullIfBlank([
            'name' => $mother['name'] ?? null,
            'phone' => UkPhoneNumber::forStorage($mother['phone'] ?? null),
            'secondaryPhone' => UkPhoneNumber::forStorage($mother['secondaryPhone'] ?? $mother['secondary_phone'] ?? null),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $location
     * @return array<string, mixed>|null
     */
    private function normaliseLocation(?array $location): ?array
    {
        if ($location === null) {
            return null;
        }

        $normalised = [
            'placeId' => $location['placeId'] ?? $location['place_id'] ?? null,
            'address' => $location['address'] ?? null,
            'postcode' => $this->normalisePostcode($location['postcode'] ?? null),
            'latitude' => $location['latitude'] ?? $location['lat'] ?? null,
            'longitude' => $location['longitude'] ?? $location['lng'] ?? $location['lon'] ?? null,
            'notes' => $this->normaliseNotes($location['notes'] ?? null),
        ];

        if (array_key_exists('bloodBikeGroupId', $location)
            || array_key_exists('blood_bike_group_id', $location)
        ) {
            $groupId = $location['bloodBikeGroupId'] ?? $location['blood_bike_group_id'];
            $normalised['bloodBikeGroupId'] = is_string($groupId) && trim($groupId) !== ''
                ? trim($groupId)
                : null;
        }

        return $normalised;
    }

    private function normalisePostcode(mixed $postcode): mixed
    {
        if (! is_string($postcode)) {
            return $postcode;
        }

        $postcode = trim($postcode);

        return $postcode === '' ? null : $postcode;
    }

    private function normaliseNotes(mixed $notes): mixed
    {
        if (! is_string($notes)) {
            return $notes;
        }

        $notes = trim($notes);

        return $notes === '' ? null : $notes;
    }

    /**
     * The deployed SPA never sends jobType, so a missing or blank value means a standard job.
     */
    private function normaliseJobType(mixed $value): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return JobType::Standard->value;
        }

        return is_string($value) ? trim($value) : $value;
    }

    /**
     * Omitted or blank means not a bereavement. Anything else is left for the `boolean` rule to judge.
     */
    private function normaliseBereavement(mixed $value): mixed
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return false;
        }

        return $value;
    }

    private function normaliseEstimate(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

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

    private function isFutureInstant(string $value): bool
    {
        try {
            return Carbon::parse($value)->isFuture();
        } catch (Throwable) {
            return false;
        }
    }
}
