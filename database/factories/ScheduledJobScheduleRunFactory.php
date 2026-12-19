<?php

namespace Database\Factories;

use App\Enums\ScheduledRunOutcome;
use App\Enums\ScheduledRunSource;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleRun;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledJobScheduleRun>
 */
class ScheduledJobScheduleRunFactory extends Factory
{
    protected $model = ScheduledJobScheduleRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'schedule_id' => ScheduledJobSchedule::factory(),
            'schedule_name' => fake()->words(3, true).' run',
            'run_date' => now('Europe/London')->toDateString(),
            'outcome' => ScheduledRunOutcome::SkippedNoRider,
            'rota_title' => null,
            'detail' => null,
            'source' => ScheduledRunSource::System,
            'created_by_user_id' => User::factory(),
        ];
    }

    public function forSchedule(ScheduledJobSchedule $schedule): static
    {
        return $this->state(fn (): array => [
            'schedule_id' => $schedule->id,
            'schedule_name' => $schedule->name,
        ]);
    }
}
