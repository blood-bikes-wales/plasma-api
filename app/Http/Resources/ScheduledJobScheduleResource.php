<?php

namespace App\Http\Resources;

use App\Models\ScheduledJobSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON shape for a recurring run template (PLM-46).
 *
 * @mixin ScheduledJobSchedule
 */
class ScheduledJobScheduleResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ScheduledJobSchedule $schedule */
        $schedule = $this->resource;

        return [
            'id' => $schedule->id,
            'name' => $schedule->name,
            'active' => $schedule->active,
            'recurrence' => [
                'days' => $this->whenLoaded(
                    'days',
                    fn () => $schedule->daySlugs(),
                    [],
                ),
                'bankHolidays' => $schedule->runs_bank_holidays,
                'onDate' => $schedule->runs_on_date?->toDateString(),
            ],
            // Provisional until the Three Rings rota-matching mechanism (PLM-47) settles.
            'rotaTitle' => $schedule->rota_title,
            'serviceAreas' => $this->whenLoaded(
                'serviceAreas',
                fn () => $schedule->serviceAreas->pluck('code')->values()->all(),
                [],
            ),
            'jobs' => $this->whenLoaded(
                'jobs',
                fn () => ScheduledJobScheduleJobResource::collection($schedule->jobs),
                [],
            ),
            'createdAt' => $schedule->created_at?->toIso8601String(),
        ];
    }
}
