<?php

namespace App\Http\Resources;

use App\Models\OperationalShift;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape matches Plasma Controller `ActiveShift`
 * (`app/routes/shifts.tsx`).
 *
 * @mixin OperationalShift
 */
class ActiveShiftResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'riderId' => (string) $this->rider->external_id,
            'riderName' => $this->rider->name,
            'bikeId' => $this->bike_id,
            'bikeRegistration' => $this->bike?->registration,
            'startMileage' => $this->startMileage(),
            'startedAt' => $this->logged_on_at?->toIso8601String(),
            'mileageVarianceReason' => $this->mileageVarianceReason(),
            'shiftType' => $this->shift_type,
            'rosterStartsAt' => $this->roster_starts_at?->toIso8601String(),
            'rosterEndsAt' => $this->roster_ends_at?->toIso8601String(),
        ];
    }
}
