<?php

namespace Database\Factories;

use App\Models\PrepCodeBatch;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrepCodeBatch>
 */
class PrepCodeBatchFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'days' => 30,
            'all_tests' => true,
        ];
    }
}
