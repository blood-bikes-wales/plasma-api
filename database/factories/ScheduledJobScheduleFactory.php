<?php

namespace Database\Factories;

use App\Enums\Weekday;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleDay;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledJobSchedule>
 */
class ScheduledJobScheduleFactory extends Factory
{
    protected $model = ScheduledJobSchedule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true).' run',
            'active' => true,
            'created_by_user_id' => User::factory(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (ScheduledJobSchedule $schedule): void {
            if ($schedule->days()->exists()) {
                return;
            }

            // Default to Mon–Fri so auth/list fixtures look like a typical weekday run.
            foreach ([Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday, Weekday::Thursday, Weekday::Friday] as $day) {
                ScheduledJobScheduleDay::query()->create([
                    'scheduled_job_schedule_id' => $schedule->id,
                    'day_of_week' => $day,
                ]);
            }
        });
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['active' => false]);
    }
}
