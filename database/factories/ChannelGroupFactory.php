<?php

namespace Database\Factories;

use App\Models\ChannelGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChannelGroup>
 */
class ChannelGroupFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Learning', 'Unwind', 'Making', 'Science', 'Music', 'Cooking', 'History', 'Travel']),
        ];
    }
}
