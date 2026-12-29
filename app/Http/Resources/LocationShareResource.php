<?php

namespace App\Http\Resources;

use App\Models\LocationShare;
use App\Services\LocationShares\LocationShareService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LocationShare
 */
class LocationShareResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(
        LocationShare $resource,
        private readonly LocationShareService $shares,
    ) {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pin = $this->pin;

        return [
            'id' => $this->id,
            'status' => $this->shares->statusFor($this->resource),
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'pin' => $pin === null ? null : [
                'latitude' => $pin->latitude,
                'longitude' => $pin->longitude,
                'submittedAt' => $pin->created_at?->toIso8601String(),
            ],
        ];
    }
}
