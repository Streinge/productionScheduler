<?php

namespace Database\Factories;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Workshop;
use App\Models\WorkshopSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WorkShopSection>
 */
class WorkshopSectionFactory extends Factory
{
    private const WORKSHOP_SCHEDULES = [
        WorkshopSectionSchedule::TwoByTwo,
        WorkshopSectionSchedule::Weekdays
    ];
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {

        return [
            "workshop_id" => Workshop::factory(),
            "name" => "Основной цех",
            "sort_order" => $this->faker->randomElement(range(10, 200, 10)),
            "short_name" => "Основной",
            "schedule" => $this->faker->randomElement(self::WORKSHOP_SCHEDULES),
            "schedule_anchor_date" => now()->subDays($this->faker->numberBetween(1, 10))->format('Y-m-d')
        ];
    }
}
