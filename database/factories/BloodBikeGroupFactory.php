<?php

namespace Database\Factories;

use App\Models\BloodBikeGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BloodBikeGroup>
 */
class BloodBikeGroupFactory extends Factory
{
    protected $model = BloodBikeGroup::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->company().' Blood Bikes',
            'active' => true,
            'sort_order' => fake()->numberBetween(100, 1000),
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['active' => false]);
    }
}
