<?php

namespace App\Http\Requests;

use App\Enums\JobType;
use App\Models\DeliveryLeg;
use App\Models\DeliveryRequest;
use App\Services\Jobs\DeliveryJobService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CollectDeliveryJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'contentsConfirmed' => $this->input('contentsConfirmed', $this->input('contents_confirmed')),
            'receiptNumber' => $this->input('receiptNumber', $this->input('receipt_number')),
            'collectedAt' => $this->input('collectedAt', $this->input('collected_at')),
            'tagNumber' => $this->input('tagNumber', $this->input('tag_number')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isMilk = $this->resolvedJobType() === JobType::Milk;

        return [
            'contentsConfirmed' => ['required', 'boolean'],
            'receiptNumber' => ['required', 'string', 'max:255'],
            'collectedAt' => ['nullable', 'date'],
            'tagNumber' => [
                Rule::requiredIf($isMilk),
                Rule::prohibitedIf(! $isMilk),
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tagNumber.required' => 'Enter the milk tracker tag number.',
            'tagNumber.prohibited' => 'Tag number can only be recorded for milk jobs.',
        ];
    }

    private function resolvedJobType(): ?JobType
    {
        $job = $this->resolvedJob();
        if ($job instanceof DeliveryRequest) {
            return $job->job_type;
        }

        return $job->request?->job_type;
    }

    private function resolvedJob(): DeliveryRequest|DeliveryLeg
    {
        $param = $this->route('job');
        if ($param instanceof DeliveryRequest || $param instanceof DeliveryLeg) {
            return $param;
        }

        return app(DeliveryJobService::class)->resolve((string) $param);
    }
}
