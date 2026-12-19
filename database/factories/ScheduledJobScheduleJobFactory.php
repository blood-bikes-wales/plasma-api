<?php

namespace Database\Factories;

use App\Models\Party;
use App\Models\Place;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleJob;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledJobScheduleJob>
 */
class ScheduledJobScheduleJobFactory extends Factory
{
    protected $model = ScheduledJobScheduleJob::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'schedule_id' => ScheduledJobSchedule::factory(),
            'position' => 1,
            'job_type' => 'standard',
            'pickup_time' => '09:00:00',
            'sender_party_id' => Party::factory(),
            'collection_place_id' => Place::factory(),
            'delivery_place_id' => Place::factory(),
            'content_label_snapshot' => 'Samples - Bloods',
        ];
    }

    public function milk(): static
    {
        return $this->state(fn (): array => [
            'job_type' => 'milk',
            'milk_millilitres' => 2500,
            'mother_party_id' => Party::factory(),
            'content_label_snapshot' => 'Milk',
        ]);
    }
}
