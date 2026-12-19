<?php

namespace Database\Factories;

use App\Models\CancellationReason;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CancellationReason>
 */
class CancellationReasonFactory extends Factory
{
    protected $model = CancellationReason::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Reason '.fake()->unique()->numberBetween(1, 1000000),
            'active' => true,
            'sort_order' => fake()->numberBetween(100, 1000),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['active' => false]);
    }

    public function other(): static
    {
        return $this->state(fn (): array => ['name' => 'Other']);
    }
}
