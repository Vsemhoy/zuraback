<?php

namespace Database\Factories;

use App\Models\Scope;
use App\Models\Specification;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Specification>
 */
class SpecificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['scope_id' => Scope::factory(), 'created_by' => User::factory(), 'number' => fake()->unique()->numberBetween(1, 1000000), 'title' => fake()->sentence(3), 'visibility' => 'private'];
    }
}
