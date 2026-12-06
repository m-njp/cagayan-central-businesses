<?php

namespace Database\Factories;

use App\Models\Barangay;
use App\Models\Municipality;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Barangay>
 */
class BarangayFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'municipality_id' => Municipality::factory(),
            // 500 to 999: Tuguegarao's real barangays are 001 to 049, which tests create by code.
            'psgc_code' => '0201529'.fake()->unique()->numberBetween(500, 999),
            'name' => fake()->unique()->streetName(),
            'urban_rural' => null,
            'population' => null,
            'population_year' => null,
            'population_source' => null,
        ];
    }

    public function withPopulation(int $population, int $year = 2024): static
    {
        return $this->state(fn () => [
            'population' => $population,
            'population_year' => $year,
            'population_source' => 'https://psa.gov.ph/',
        ]);
    }
}
