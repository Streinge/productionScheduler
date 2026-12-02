<?php

namespace Database\Factories;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkshopSectionAverageProductivity>
 */
class WorkshopSectionAverageProductivityFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            "workshop_section_id" => WorkshopSection::factory(),
            "operation" => ProductivityOperation::Sewing,
            "measure" => ProductivityMeasure::Cost,
            "is_actual" => false,
            "updated_head_production_at" => now(),
            "productivity" => $this->faker->randomElement(range(5000, 10000, 100))
        ];
    }

    public function actual(): static
    {
        return $this->state(["is_actual" => true]);
    }

    public function operation(ProductivityOperation $operation): static
    {
        return $this->state(["operation" => $operation]);
    }

    /**
     * Хвостовая операция, заданная процентом от стоимости пошива.
     */
    public function percent(ProductivityOperation $operation, int $percent): static
    {
        return $this->state([
            "operation" => $operation,
            "measure" => ProductivityMeasure::Percent,
            "productivity" => $percent
        ]);
    }
}
