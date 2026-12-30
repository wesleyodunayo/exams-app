<?php

namespace Database\Factories;

use App\Models\PrepPackage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PrepPackage>
 */
class PrepPackageFactory extends Factory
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
            'price_naira' => 3000,
            'days' => 30,
            'all_tests' => true,
            'is_on_sale' => true,
        ];
    }
}
