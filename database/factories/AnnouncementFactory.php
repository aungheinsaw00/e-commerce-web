<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class AnnouncementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(5),
            'description' => fake()->paragraph(),
            'audience' => 'all',
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addWeek(),
            'is_active' => true,
        ];
    }
}
