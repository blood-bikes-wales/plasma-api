<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreLocationSharePinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $bounds = config('location_share.bounds');

        return [
            'latitude' => [
                'required',
                'numeric',
                'between:'.$bounds['min_lat'].','.$bounds['max_lat'],
            ],
            'longitude' => [
                'required',
                'numeric',
                'between:'.$bounds['min_lng'].','.$bounds['max_lng'],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'latitude.between' => 'That location is outside the United Kingdom.',
            'longitude.between' => 'That location is outside the United Kingdom.',
        ];
    }
}
