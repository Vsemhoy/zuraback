<?php

namespace Database\Factories;

use App\Models\Specification;
use App\Models\SpecificationRevision;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpecificationRevision>
 */
class SpecificationRevisionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['specification_id' => Specification::factory(), 'created_by' => fn (array $attributes) => Specification::query()->findOrFail($attributes['specification_id'])->created_by, 'version' => 1, 'snapshot' => ['format' => 'zuratax-specifier', 'format_version' => 1, 'items' => []], 'content_hash' => hash('sha256', 'fixture')];
    }
}
