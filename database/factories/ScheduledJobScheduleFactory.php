<?php

namespace Database\Factories;

use App\Models\ScheduledJobSchedule;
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
            'runs_weekdays' => true,
            'active' => true,
            'created_by_user_id' => User::factory(),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['active' => false]);
    }
}
