<?php

namespace Tests\Feature;

use App\Enums\PostSewingOperation;
use App\Enums\WorkshopSectionSchedule;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\PostSewingTime;
use App\Support\ProductionTimeCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class ProductionTimeCalculatorTest extends TestCase
{
    use RefreshDatabase;

    /** Производительность участка в тестах: одна смена «съедает» ровно 10 000 рублей заказа. */
    private const PRODUCTIVITY = 10000;

    /** Смена — с 08:00 до 20:00 (решение пользователя 2026-10-02). */
    public function testOneShiftTakesWholeShift(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        $this->assertSame(
            "2026-09-21T20:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY,
                "2026-09-21T08:00:00+05:00"
            )
        );
    }

    public function testHalfShiftTakesHalfOfTheShift(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        $this->assertSame(
            "2026-09-21T14:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY / 2,
                "2026-09-21T08:00:00+05:00"
            )
        );
    }

    public function testDailyScheduleWorksOnWeekend(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        // Две смены с утра пятницы — вторая в субботу: для графика 2/2 это
        // рабочий день.
        $this->assertSame(
            "2026-09-26T20:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY * 2,
                "2026-09-25T08:00:00+05:00"
            )
        );
    }

    public function testWeekdayScheduleSkipsWeekend(): void
    {
        $section = $this->section(WorkshopSectionSchedule::Weekdays);

        // Две смены с утра пятницы — вторая в понедельник, суббота и
        // воскресенье не в счёт.
        $this->assertSame(
            "2026-09-28T20:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY * 2,
                "2026-09-25T08:00:00+05:00"
            )
        );
    }

    public function testWeekdayScheduleCountsSeveralShifts(): void
    {
        $section = $this->section(WorkshopSectionSchedule::Weekdays);

        // Три смены с утра понедельника — до вечера среды.
        $this->assertSame(
            "2026-09-23T20:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY * 3,
                "2026-09-21T08:00:00+05:00"
            )
        );
    }

    public function testWeekdayScheduleMovesFinishOffWeekend(): void
    {
        $section = $this->section(WorkshopSectionSchedule::Weekdays);

        // С 20:00 пятницы работы нет — полсмены идут с 08:00 понедельника.
        $this->assertSame(
            "2026-09-28T14:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY / 2,
                "2026-09-25T20:00:00+05:00"
            )
        );
    }

    public function testNightIsNotWorked(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        // Смена с 14:00: шесть часов до 20:00, остальные шесть — с 08:00 утра.
        $this->assertSame(
            "2026-09-22T14:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY,
                "2026-09-21T14:00:00+05:00"
            )
        );
    }

    public function testStartBeforeShiftWaitsForIt(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        $this->assertSame(
            "2026-09-21T14:00:00+05:00",
            ProductionTimeCalculator::getSewingFinishDateTime(
                $section->id,
                self::PRODUCTIVITY / 2,
                "2026-09-21T00:00:00+05:00"
            )
        );
    }

    public function testSectionWithoutActualProductivityIsRejected(): void
    {
        $section = WorkshopSection::factory()->create();

        $this->expectException(RuntimeException::class);

        ProductionTimeCalculator::getSewingFinishDateTime(
            $section->id,
            self::PRODUCTIVITY,
            "2026-09-21T08:00:00+05:00"
        );
    }

    public function testOutdatedProductivityIsNotUsed(): void
    {
        $section = WorkshopSection::factory()->create();

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->create(["is_actual" => false, "productivity" => self::PRODUCTIVITY]);

        $this->expectException(RuntimeException::class);

        ProductionTimeCalculator::getSewingFinishDateTime(
            $section->id,
            self::PRODUCTIVITY,
            "2026-09-21T08:00:00+05:00"
        );
    }

    public function testReadyAtAddsPostSewingTime(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        $postSewingTime = PostSewingTime::empty()
            ->with(PostSewingOperation::Fittings, 120)
            ->with(PostSewingOperation::Packaging, 60);

        $this->assertSame(
            "2026-09-21T11:00:00+05:00",
            ProductionTimeCalculator::getReadyAtDateTime(
                $section->id,
                "2026-09-21T08:00:00+05:00",
                $postSewingTime
            )
        );
    }

    public function testReadyAtMovesOffWeekendOnWeekdaySchedule(): void
    {
        $section = $this->section(WorkshopSectionSchedule::Weekdays);

        $postSewingTime = PostSewingTime::empty()->with(PostSewingOperation::Packaging, 120);

        // Конец пошива — пятница 23:00: хвост идёт с 08:00 понедельника.
        $this->assertSame(
            "2026-09-28T10:00:00+05:00",
            ProductionTimeCalculator::getReadyAtDateTime(
                $section->id,
                "2026-09-25T23:00:00+05:00",
                $postSewingTime
            )
        );
    }

    public function testReadyAtIsNotMovedOnDailySchedule(): void
    {
        $section = $this->section(WorkshopSectionSchedule::TwoByTwo);

        $postSewingTime = PostSewingTime::empty()->with(PostSewingOperation::Packaging, 120);

        // Ночью хвост не идёт: с 08:00 субботы, у 2/2 это рабочий день.
        $this->assertSame(
            "2026-09-26T10:00:00+05:00",
            ProductionTimeCalculator::getReadyAtDateTime(
                $section->id,
                "2026-09-25T23:00:00+05:00",
                $postSewingTime
            )
        );
    }

    private function section(WorkshopSectionSchedule $schedule): WorkshopSection
    {
        $section = WorkshopSection::factory()->create(["schedule" => $schedule]);

        WorkshopSectionAverageProductivity::factory()
            ->for($section)
            ->create(["is_actual" => true, "productivity" => self::PRODUCTIVITY]);

        return $section;
    }
}
