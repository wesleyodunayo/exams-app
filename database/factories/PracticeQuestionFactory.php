<?php

namespace Database\Factories;

use App\Models\PracticeQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PracticeQuestion>
 */
class PracticeQuestionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'position' => fake()->numberBetween(1, 20),
            'stem' => fake()->sentence().'?',
            'type' => 'single_choice',
            'options' => ['First', 'Second', 'Third', 'Fourth'],
            'correct' => [1],
            'is_active' => true,
        ];
    }

    public function multi(): static
    {
        return $this->state(['type' => 'multi_select', 'correct' => [1, 3]]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
