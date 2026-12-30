<?php

namespace Database\Factories;

use App\Models\PrepStudent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrepStudent>
 */
class PrepStudentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'a-long-password1',
            'is_active' => true,
        ];
    }
}
