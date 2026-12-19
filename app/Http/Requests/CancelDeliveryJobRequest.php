<?php

namespace App\Http\Requests;

use App\Models\CancellationReason;
use App\Support\OtherContents;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CancelDeliveryJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'note' => OtherContents::normalise($this->input('note')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reasonId' => [
                'required',
                'uuid',
                Rule::exists('cancellation_reasons', 'id')->where('active', true),
            ],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('reasonId') || $this->input('note') !== null) {
                    return;
                }

                $reason = CancellationReason::query()->find($this->input('reasonId'));

                if ($reason?->requiresNote()) {
                    $validator->errors()->add('note', 'Explain why the job was cancelled.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reasonId.required' => 'Choose a reason for cancelling the job.',
            'reasonId.uuid' => 'Choose a reason from the list.',
            'reasonId.exists' => 'Choose a reason from the list.',
        ];
    }
}
