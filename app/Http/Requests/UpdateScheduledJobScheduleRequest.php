<?php

namespace App\Http\Requests;

use App\Enums\JobType;
use App\Enums\Weekday;
use App\Models\ScheduledJobSchedule;
use App\Rules\ActiveServiceAreaCode;
use App\Rules\UkPhoneNumber;
use App\Support\MilkContents;
use App\Support\OtherContents;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Full replace of a schedule's header and fixed-job list (same shape as
 * create), plus the active toggle used by deactivate/reactivate.
 */
class UpdateScheduledJobScheduleRequest extends FormRequest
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

        $jobs = $this->input('jobs');
        $jobs = is_array($jobs) ? array_map(fn (mixed $job): mixed => $this->normaliseJob($job), $jobs) : $jobs;

        $payload = [];

        if ($this->exists('name')) {
            $payload['name'] = is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name');
        }

        if ($this->exists('serviceAreas') || $this->exists('service_areas')) {
            $payload['serviceAreas'] = $serviceAreas;
        }

        if ($this->exists('runsDays')) {
            $payload['runsDays'] = $this->normaliseRunsDays($this->input('runsDays'));
        }

        if ($this->exists('runsBankHolidays')) {
            $payload['runsBankHolidays'] = filter_var($this->input('runsBankHolidays'), FILTER_VALIDATE_BOOLEAN);
        }

        if ($this->exists('runsOnDate')) {
            $payload['runsOnDate'] = is_string($this->input('runsOnDate'))
                ? (trim($this->input('runsOnDate')) === '' ? null : trim($this->input('runsOnDate')))
                : $this->input('runsOnDate');
        }

        if ($this->exists('rotaTitle')) {
            $value = $this->input('rotaTitle');
            $payload['rotaTitle'] = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        if ($this->exists('active')) {
            $payload['active'] = filter_var($this->input('active'), FILTER_VALIDATE_BOOLEAN);
        }

        if ($this->exists('jobs')) {
            $payload['jobs'] = $jobs;
        }

        $this->merge($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'serviceAreas' => ['sometimes', 'required', 'array', 'min:1'],
            'serviceAreas.*' => ['required', 'string', 'max:16', new ActiveServiceAreaCode],
            'runsDays' => ['sometimes', 'array'],
            'runsDays.*' => ['required', 'string', Rule::in(Weekday::slugs())],
            'runsBankHolidays' => ['sometimes', 'boolean'],
            'runsOnDate' => ['sometimes', 'nullable', 'date'],
            'rotaTitle' => ['sometimes', 'nullable', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
        ];

        if ($this->exists('jobs')) {
            $rules['jobs'] = ['required', 'array', 'min:1'];
            $rules = [...$rules, ...$this->jobRules()];
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function jobRules(): array
    {
        return [
            'jobs.*.jobType' => ['required', Rule::enum(JobType::class)],
            'jobs.*.pickupTime' => ['required', 'date_format:H:i'],
            'jobs.*.sender' => ['required', 'array'],
            'jobs.*.sender.name' => ['required', 'string', 'max:255'],
            'jobs.*.sender.phone' => ['required', 'string', 'max:50', new UkPhoneNumber],
            'jobs.*.sender.organisation' => ['nullable', 'string', 'max:255'],
            'jobs.*.milkMillilitres' => [
                'nullable',
                'integer',
                'gt:0',
                'max:'.JobType::MAX_MILK_MILLILITRES,
            ],
            'jobs.*.isBereavement' => ['boolean'],
            'jobs.*.mother' => ['prohibited_if:jobs.*.jobType,standard', 'nullable', 'array'],
            'jobs.*.mother.name' => ['required_if:jobs.*.jobType,milk', 'nullable', 'string', 'max:255'],
            'jobs.*.mother.phone' => ['required_if:jobs.*.jobType,milk', 'nullable', 'string', 'max:50', new UkPhoneNumber],
            'jobs.*.mother.secondaryPhone' => ['nullable', 'string', 'max:50', new UkPhoneNumber],
            'jobs.*.collection' => ['required', 'array'],
            'jobs.*.collection.placeId' => ['required', 'string', 'max:255'],
            'jobs.*.collection.address' => ['required', 'string', 'max:500'],
            'jobs.*.collection.postcode' => ['nullable', 'string', 'max:10'],
            'jobs.*.collection.latitude' => ['required', 'numeric', 'between:-90,90'],
            'jobs.*.collection.longitude' => ['required', 'numeric', 'between:-180,180'],
            'jobs.*.collection.notes' => ['nullable', 'string', 'max:500'],
            'jobs.*.collection.bloodBikeGroupId' => [
                'nullable',
                'uuid',
                Rule::exists('blood_bike_groups', 'id')->where('active', true),
            ],
            'jobs.*.delivery' => ['required', 'array'],
            'jobs.*.delivery.placeId' => ['required', 'string', 'max:255'],
            'jobs.*.delivery.address' => ['required', 'string', 'max:500'],
            'jobs.*.delivery.postcode' => ['nullable', 'string', 'max:10'],
            'jobs.*.delivery.latitude' => ['required', 'numeric', 'between:-90,90'],
            'jobs.*.delivery.longitude' => ['required', 'numeric', 'between:-180,180'],
            'jobs.*.delivery.notes' => ['nullable', 'string', 'max:500'],
            'jobs.*.delivery.bloodBikeGroupId' => [
                'nullable',
                'uuid',
                Rule::exists('blood_bike_groups', 'id')->where('active', true),
            ],
            'jobs.*.contents' => [
                'required',
                'string',
                'max:2000',
                Rule::exists('job_content_types', 'name')->where('active', true),
            ],
            'jobs.*.otherContents' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $validator->errors()->isEmpty()) {
                return;
            }

            if ($this->hasRecurrenceInput() && ! $this->hasAnyRecurrence()) {
                $validator->errors()->add(
                    'runsDays',
                    'Choose at least one day this run happens, or a single date.',
                );
            }

            foreach ((array) $this->input('jobs', []) as $index => $job) {
                if (! is_array($job)) {
                    continue;
                }

                $contents = is_string($job['contents'] ?? null) ? $job['contents'] : '';
                $other = OtherContents::normalise($job['otherContents'] ?? null);
                if (OtherContents::isOtherName($contents) && $other === null) {
                    $validator->errors()->add("jobs.{$index}.otherContents", 'Describe the other contents.');
                }
                if (! OtherContents::isOtherName($contents) && $other !== null) {
                    $validator->errors()->add(
                        "jobs.{$index}.otherContents",
                        'A description is only for the Other contents entry.',
                    );
                }

                $isMilk = ($job['jobType'] ?? null) === JobType::Milk->value;
                if ($isMilk && ! MilkContents::isMilkName($contents)) {
                    $validator->errors()->add(
                        "jobs.{$index}.contents",
                        'A milk job must have Milk contents.',
                    );
                }

                $needsMilkQuantity = $isMilk || MilkContents::isMilkName($contents);
                $milkMillilitres = $job['milkMillilitres'] ?? null;
                if ($needsMilkQuantity && ($milkMillilitres === null || $milkMillilitres === '')) {
                    $validator->errors()->add(
                        "jobs.{$index}.milkMillilitres",
                        'Enter how much milk is being collected.',
                    );
                }
                if (! $needsMilkQuantity && $milkMillilitres !== null && $milkMillilitres !== '') {
                    $validator->errors()->add(
                        "jobs.{$index}.milkMillilitres",
                        'Milk quantity can only be recorded for milk jobs.',
                    );
                }

                if (! $isMilk && filter_var($job['isBereavement'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $validator->errors()->add(
                        "jobs.{$index}.isBereavement",
                        'Bereavement can only be recorded for milk jobs.',
                    );
                }
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter a name for the recurring run.',
            'serviceAreas.required' => 'Choose at least one service area.',
            'jobs.required' => 'Add at least one fixed job.',
            'jobs.*.contents.required' => 'Choose the contents.',
            'jobs.*.contents.exists' => 'Choose the contents from the list.',
            'jobs.*.milkMillilitres.required_if' => 'Enter how much milk is being collected.',
            'jobs.*.milkMillilitres.prohibited_if' => 'Milk quantity can only be recorded for milk jobs.',
            'jobs.*.pickupTime.required' => 'Enter a pickup time.',
            'jobs.*.pickupTime.date_format' => 'Enter a pickup time as HH:MM.',
            'jobs.*.mother.name.required_if' => "Enter the mother's name.",
            'jobs.*.mother.phone.required_if' => "Enter the mother's phone number.",
            'jobs.*.collection.placeId.required' => 'Collection location must include a Google Place ID.',
            'jobs.*.delivery.placeId.required' => 'Delivery location must include a Google Place ID.',
        ];
    }

    private function hasRecurrenceInput(): bool
    {
        return $this->exists('runsDays') || $this->exists('runsBankHolidays') || $this->exists('runsOnDate');
    }

    private function hasAnyRecurrence(): bool
    {
        /** @var ScheduledJobSchedule $schedule */
        $schedule = $this->route('schedule');

        if ($this->exists('runsDays')) {
            $runsDays = $this->input('runsDays');
            if (is_array($runsDays) && $runsDays !== []) {
                return true;
            }
        }

        if (! $this->exists('runsDays') && $schedule->days()->exists()) {
            return true;
        }

        $bankHolidays = $this->exists('runsBankHolidays')
            ? $this->boolean('runsBankHolidays')
            : $schedule->runs_bank_holidays;
        if ($bankHolidays) {
            return true;
        }

        $runsOnDate = $this->exists('runsOnDate') ? $this->input('runsOnDate') : $schedule->runs_on_date;

        return $runsOnDate !== null && $runsOnDate !== '';
    }

    /**
     * @return list<string>
     */
    private function normaliseRunsDays(mixed $days): array
    {
        if (! is_array($days)) {
            return [];
        }

        $normalised = [];
        foreach ($days as $day) {
            if (! is_string($day)) {
                continue;
            }

            $slug = strtolower(trim($day));
            if ($slug === '' || isset($normalised[$slug])) {
                continue;
            }

            $normalised[$slug] = $slug;
        }

        return array_values($normalised);
    }

    /**
     * @return array<string, mixed>|mixed
     */
    private function normaliseJob(mixed $job): mixed
    {
        if (! is_array($job)) {
            return $job;
        }

        $jobType = is_string($job['jobType'] ?? null) && trim($job['jobType']) !== ''
            ? trim($job['jobType'])
            : JobType::Standard->value;

        $job['jobType'] = $jobType;
        $job['isBereavement'] = filter_var($job['isBereavement'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $job['pickupTime'] = is_string($job['pickupTime'] ?? null) && trim($job['pickupTime']) !== ''
            ? trim($job['pickupTime'])
            : null;
        $job['sender'] = $this->normaliseSender(Arr::get($job, 'sender'));
        $job['mother'] = $jobType === JobType::Milk->value ? $this->normaliseMother($job['mother'] ?? null) : null;
        $job['collection'] = $this->normaliseLocation(Arr::get($job, 'collection'));
        $job['delivery'] = $this->normaliseLocation(Arr::get($job, 'delivery'));
        $job['otherContents'] = OtherContents::normalise($job['otherContents'] ?? null);

        return $job;
    }

    private function normaliseSender(mixed $sender): mixed
    {
        if (! is_array($sender)) {
            return $sender;
        }

        return [
            'name' => $sender['name'] ?? null,
            'phone' => UkPhoneNumber::forStorage($sender['phone'] ?? null),
            'organisation' => $this->normaliseOptionalText($sender['organisation'] ?? null),
        ];
    }

    private function normaliseMother(mixed $mother): mixed
    {
        if (! is_array($mother)) {
            return $mother;
        }

        return [
            'name' => $mother['name'] ?? null,
            'phone' => UkPhoneNumber::forStorage($mother['phone'] ?? null),
            'secondaryPhone' => UkPhoneNumber::forStorage($mother['secondaryPhone'] ?? null),
        ];
    }

    private function normaliseLocation(mixed $location): mixed
    {
        if (! is_array($location)) {
            return $location;
        }

        $normalised = [
            'placeId' => $location['placeId'] ?? null,
            'address' => $location['address'] ?? null,
            'postcode' => $this->normaliseOptionalText($location['postcode'] ?? null),
            'latitude' => $location['latitude'] ?? null,
            'longitude' => $location['longitude'] ?? null,
            'notes' => $this->normaliseOptionalText($location['notes'] ?? null),
        ];

        if (array_key_exists('bloodBikeGroupId', $location)) {
            $groupId = $location['bloodBikeGroupId'];
            $normalised['bloodBikeGroupId'] = is_string($groupId) && trim($groupId) !== ''
                ? trim($groupId)
                : null;
        }

        return $normalised;
    }

    private function normaliseOptionalText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
