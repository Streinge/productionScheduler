<?php

namespace Database\Factories;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Seamstress>
 */
class SeamstressFactory extends Factory
{
    private const SURNAMES = [
        'Иванова', 'Петрова', 'Сидорова', 'Кузнецова', 'Смирнова',
        'Попова', 'Васильева', 'Морозова', 'Волкова', 'Соколова',
    ];

    public function definition(): array
    {
        return [
            'onec_ref' => bin2hex(random_bytes(16)),
            'name' => $this->faker->randomElement(self::SURNAMES).' '.$this->faker->randomLetter().'.',
            'workshop_section_id' => null,
            'monthly_salary' => null,
            'schedule' => null,
            'schedule_anchor_date' => null,
        ];
    }

    public function onWeekdays(string $monthlySalary = '42000.00'): static
    {
        return $this->state([
            'monthly_salary' => $monthlySalary,
            'schedule' => WorkshopSectionSchedule::Weekdays,
        ]);
    }

    public function onTwoByTwo(string $anchor, string $monthlySalary = '42000.00'): static
    {
        return $this->state([
            'monthly_salary' => $monthlySalary,
            'schedule' => WorkshopSectionSchedule::TwoByTwo,
            'schedule_anchor_date' => $anchor,
        ]);
    }
}
