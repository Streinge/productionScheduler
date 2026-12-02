<?php

namespace Database\Factories;

use App\Models\Workshop;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Workshop>
 */
class WorkshopFactory extends Factory
{

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = $this->faker->randomElement(array_keys(Workshop::WORKSHOP_NAMES));
        return [
            "icon_path" => $this->faker->filePath(),
            "name" => $name,
            "sort_order" => $this->faker->randomElement(range(10, 80, 10)),
            "short_name" => Workshop::WORKSHOP_NAMES[$name]
        ];
    }
}
