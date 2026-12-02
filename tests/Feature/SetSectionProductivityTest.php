<?php

namespace Tests\Feature;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use App\Enums\ProductivityUnit;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Illuminate\Support\Collection;
use Tests\TestCase;

class SetSectionProductivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
    }

    public function testEverySectionIsAskedAndStored(): void
    {
        $command = $this->artisan('sections:productivity');

        $this->expectAllQuestions($command, '8000');

        // Без явного run() PendingCommand выполнится только при уничтожении
        // переменной, то есть уже после проверок ниже.
        $command->assertExitCode(0)->run();

        $this->assertSame(
            $this->sections()->count() + $this->sewingSections()->count() * count(ProductivityOperation::tail()),
            WorkshopSectionAverageProductivity::query()->where('is_actual', true)->count()
        );
    }

    public function testEmptyAnswerLeavesSectionUntouched(): void
    {
        $command = $this->artisan('sections:productivity');

        $this->expectAllQuestions($command, '');

        // Без явного run() PendingCommand выполнится только при уничтожении
        // переменной, то есть уже после проверок ниже.
        $command->assertExitCode(0)->run();

        $this->assertSame(0, WorkshopSectionAverageProductivity::query()->count());
    }

    public function testTailIsAskedOnlyForSewingSections(): void
    {
        $embroidery = $this->sections()->first(
            fn (WorkshopSection $section) => $section->name === 'Участок вышивки'
        );

        $this->assertNotNull($embroidery);
        $this->assertFalse($this->sewingSections()->keyBy('id')->has($embroidery->id));

        $command = $this->artisan('sections:productivity');

        // Лишний вопрос, которого нет в ожиданиях, обрушил бы прогон: так и
        // проверяется, что вышивку с логотипами о хвосте не спрашивают.
        $this->expectAllQuestions($command, '');

        $command->assertExitCode(0)->run();
    }

    public function testTailIsStoredAsPercentOfSewingTime(): void
    {
        $sewing = $this->sewingSections()->first();

        $command = $this->artisan('sections:productivity');

        $this->expectAllQuestions($command, '', [
            $this->title($sewing, ProductivityOperation::Fittings) => '12'
        ]);

        // Без явного run() PendingCommand выполнится только при уничтожении
        // переменной, то есть уже после проверок ниже.
        $command->assertExitCode(0)->run();

        $stored = WorkshopSectionAverageProductivity::actualFor(
            $sewing->id,
            ProductivityOperation::Fittings
        );

        $this->assertSame(12, (int) $stored->productivity);
        $this->assertSame(ProductivityMeasure::Percent, $stored->measure);
        $this->assertNull(
            WorkshopSectionAverageProductivity::actualFor($sewing->id, ProductivityOperation::Sewing)
        );
    }

    public function testNewValueReplacesTheActualOneAndKeepsHistory(): void
    {
        $first = $this->sections()->first();

        foreach ([['8000', 1], ['9500', 2]] as [$answer, $expectedRows]) {
            $command = $this->artisan('sections:productivity');

            $this->expectAllQuestions($command, '', [
                $this->title($first, ProductivityOperation::Sewing) => $answer
            ]);

            // Без явного run() PendingCommand выполнится только при уничтожении
            // переменной, то есть уже после проверок ниже.
            $command->assertExitCode(0)->run();

            $this->assertSame($expectedRows, $first->averageProductivities()->count());
        }

        $this->assertSame(1, $first->averageProductivities()->where('is_actual', true)->count());
        $this->assertSame(9500, WorkshopSectionAverageProductivity::getProductivityBySectionId($first->id));
    }

    public function testEmbroiderySectionIsAskedInStitches(): void
    {
        $embroidery = $this->sections()->first(
            fn (WorkshopSection $section) => $section->productivity_unit === ProductivityUnit::Stitches
        );

        $this->assertNotNull($embroidery, 'Вышивальный участок должен меряться стежками');
        $this->assertStringContainsString(
            'стежков за смену',
            $this->title($embroidery, ProductivityOperation::Sewing)
        );
    }

    public function testWrongAnswerIsAskedAgain(): void
    {
        $first = $this->sections()->first();
        $title = $this->title($first, ProductivityOperation::Sewing);

        // Тот же вопрос задаётся трижды: «ноль целых» и «0» отвергаются,
        // принимается только третий ответ. Сообщение об ошибке идёт в поток
        // ошибок, который expectsOutputToContain не видит, поэтому проверяем
        // поведение — повторный вопрос и итоговое значение.
        $command = $this->artisan('sections:productivity')
            ->expectsQuestion($title, 'ноль целых')
            ->expectsQuestion($title, '0')
            ->expectsQuestion($title, '7000');

        $this->expectAllQuestions($command, '', skipFirstSewing: true);

        // Без явного run() PendingCommand выполнится только при уничтожении
        // переменной, то есть уже после проверок ниже.
        $command->assertExitCode(0)->run();

        $this->assertSame(7000, WorkshopSectionAverageProductivity::getProductivityBySectionId($first->id));
    }

    /**
     * Перечисляет вопросы команды в том же порядке, в каком она их задаёт.
     *
     * @param  array<string, string>  $answers  ответ на отдельные вопросы по их тексту
     */
    private function expectAllQuestions(
        PendingCommand $command,
        string $default,
        array $answers = [],
        bool $skipFirstSewing = false
    ): void {
        $sewingSections = $this->sewingSections()->keyBy('id');
        $first = true;

        foreach ($this->sections() as $section) {
            $operations = [ProductivityOperation::Sewing];

            if ($sewingSections->has($section->id)) {
                $operations = array_merge($operations, ProductivityOperation::tail());
            }

            foreach ($operations as $operation) {
                $title = $this->title($section, $operation);

                if ($first && $skipFirstSewing) {
                    $first = false;

                    continue;
                }

                $first = false;

                $command->expectsQuestion($title, $answers[$title] ?? $default);
            }
        }
    }

    /**
     * @return Collection<int, WorkshopSection>
     */
    private function sections(): Collection
    {
        return (new DepartmentMap())->workingSections();
    }

    /**
     * @return Collection<int, WorkshopSection>
     */
    private function sewingSections(): Collection
    {
        return (new DepartmentMap())->sewingSections();
    }

    private function title(WorkshopSection $section, ProductivityOperation $operation): string
    {
        if ($operation === ProductivityOperation::Sewing) {
            return sprintf(
                '%s — %s (%s)',
                $section->workshop->name,
                $section->name,
                $section->productivity_unit->label()
            );
        }

        return sprintf(
            '%s — %s — %s (%s)',
            $section->workshop->name,
            $section->name,
            $operation->label(),
            ProductivityMeasure::Percent->label()
        );
    }
}
