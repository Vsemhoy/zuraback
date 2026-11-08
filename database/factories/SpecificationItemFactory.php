<?php

namespace Database\Factories;

use App\Models\Specification;
use App\Models\SpecificationItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpecificationItem>
 */
class SpecificationItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['specification_id' => Specification::factory(), 'number' => fake()->unique()->numberBetween(1, 1000000), 'title' => fake()->sentence(3), 'acceptance_criteria' => []];
    }
}
