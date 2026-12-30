<?php

namespace Database\Factories;

use App\Models\PrepTest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrepTest>
 */
class PrepTestFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->words(3, true),
            'mode' => 'study',
            'minutes' => null,
            'is_published' => true,
        ];
    }
}
