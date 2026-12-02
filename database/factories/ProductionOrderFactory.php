<?php

namespace Database\Factories;

use App\Enums\OrderType;
use App\Models\ProductionOrder;
use App\Models\WorkshopSection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductionOrder>
 */
class ProductionOrderFactory extends Factory
{
    protected $model = ProductionOrder::class;

    private const LETTERS = [
        'А','Б','В','Г','Д','Е','Ж','З','И','К','Л','М','Н','О',
        'П','Р','С','Т','У','Ф','Х','Ц','Ч','Ш','Щ','Э','Ю','Я',
    ];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $letter = $this->faker->randomElement(self::LETTERS);
        $number = sprintf('%s%010d', $letter, $this->faker->unique()->numberBetween(1, 9999999999));
        $base = now()->toImmutable();
        $year = $base->year;
        $createdByManager = $base->subDays($this->faker->numberBetween(1, 10));
        $desiredReadyAt = $base->addDays($this->faker->numberBetween(14, 21));

        return [
            "order_number" => $number,
            "counterparty" => $this->faker->company(),
            "order_year" => $year,
            "workshop_section_id" => WorkshopSection::factory(),
            "desired_ready_at" => $desiredReadyAt->format('Y-m-d'),
            "approved_by_sales_head_at" => $base->format('Y-m-d'),
            "approved_by_sales_head" => true,
            "planned_production_at" => null,
            "approved_by_manager_at" => $createdByManager,
            "manager_id" => User::factory(),
            "order_type" => OrderType::Workwear
        ];
    }
}
