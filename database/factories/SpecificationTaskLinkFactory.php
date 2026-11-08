<?php

namespace Database\Factories;

use App\Models\SpecificationItem;
use App\Models\SpecificationTaskLink;
use App\Models\Task;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpecificationTaskLink>
 */
class SpecificationTaskLinkFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['specification_item_id' => SpecificationItem::factory(), 'created_by' => fn (array $attributes) => SpecificationItem::query()->findOrFail($attributes['specification_item_id'])->specification->created_by, 'task_id' => function (array $attributes): string {
            $document = SpecificationItem::query()->findOrFail($attributes['specification_item_id'])->specification;

            return Task::factory()->create(['scope_id' => $document->scope_id, 'project_id' => $document->project_id, 'created_by' => $document->created_by])->id;
        }];
    }
}
