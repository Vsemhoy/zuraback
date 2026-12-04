<?php

namespace Database\Factories;

use App\Models\ChatGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

class ChatTopicFactory extends Factory
{
    public function definition(): array
    {
        return ['chat_group_id' => ChatGroup::factory(), 'title' => fake()->sentence(3), 'model' => config('chat.model')];
    }
}
