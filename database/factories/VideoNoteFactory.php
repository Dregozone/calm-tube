<?php

namespace Database\Factories;

use App\Models\Video;
use App\Models\VideoNote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VideoNote>
 */
class VideoNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'video_id' => Video::factory(),
            'body' => fake()->sentence(),
            'at_seconds' => null,
        ];
    }

    public function at(int $seconds): static
    {
        return $this->state(fn (): array => ['at_seconds' => $seconds]);
    }
}
