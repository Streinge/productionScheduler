<?php

namespace Database\Factories;

use App\Enums\SewingCostSource;
use App\Models\Product;
use App\Models\ProductSewingCost;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductSewingCost>
 */
class ProductSewingCostFactory extends Factory
{
    protected $model = ProductSewingCost::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            "product_id" => Product::factory(),
            "sewing_cost" => $this->faker->randomElement(range(120, 900, 10)),
            "effective_at" => now()->format('Y-m-d'),
            "source" => SewingCostSource::OneC,
            "entered_by_id" => null,
            "is_actual" => false
        ];
    }

    public function actual(): static
    {
        return $this->state(fn (array $attributes) => ["is_actual" => true]);
    }
}
