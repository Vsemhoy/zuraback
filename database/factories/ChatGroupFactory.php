<?php

namespace Database\Factories;

use App\Models\Scope;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class ChatGroupFactory extends Factory
{
    public function definition(): array
    {
        return ['scope_id' => Scope::factory(), 'user_id' => User::factory(), 'title' => fake()->sentence(3)];
    }
}
