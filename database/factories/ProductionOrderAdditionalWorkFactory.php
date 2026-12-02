<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderAdditionalWork;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductionOrderAdditionalWork>
 */
class ProductionOrderAdditionalWorkFactory extends Factory
{
    protected $model = ProductionOrderAdditionalWork::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            "production_order_id" => ProductionOrder::factory(),
            "product_id" => Product::factory(),
            "quantity" => $this->faker->numberBetween(5, 200)
        ];
    }
}
