<?php

namespace App\Http\Controllers;

use App\Enums\ProductivityMode;
use App\Enums\ProductivityOperation;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\Planning\ProductivityModeSetting;
use App\Support\Planning\FinishingOperationsSetting;
use App\Support\Planning\SectionProductivity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Экран производительности участков — то же, что консольная
 * `sections:productivity`, но на сервере заказчика консоли у начальника
 * производства нет, а без этих чисел план не собирается вообще.
 */
class SectionProductivityController extends Controller
{
    public function __construct(
        private readonly DepartmentMap $departments,
        private readonly SectionProductivity $productivity,
        private readonly ProductivityModeSetting $mode,
        private readonly FinishingOperationsSetting $finishing
    ) {}

    public function show(): Response
    {
        $sections = $this->departments->workingSections();

        return Inertia::render('SectionProductivity', [
            'workshops' => $this->workshops($sections),
            'missing' => $this->missing($sections),
            'mode' => $this->mode->current()->value,
            'finishing' => $this->finishing->current(),
            'modes' => collect(ProductivityMode::cases())
                ->map(fn (ProductivityMode $mode) => ['value' => $mode->value, 'label' => $mode->label()])
                ->all(),
            'modeChangedBy' => $this->mode->record()?->updatedBy?->name,
            'modeChangedAt' => $this->mode->record()?->updated_at?->format('Y-m-d H:i')
        ]);
    }

    public function setMode(Request $request): RedirectResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::enum(ProductivityMode::class)]]);
        $mode = ProductivityMode::from($data['mode']);

        $this->mode->set($mode, $request->user());

        return back()->with('status', "Производительность считается: {$mode->label()}. Действует со следующей сборки плана");
    }

    /**
     * Сохранение: новое значение — новая строка истории.
     *
     * Пишутся только изменившиеся: иначе каждое открытие экрана плодило бы по
     * строке на участок, и история перестала бы отвечать на вопрос «когда это
     * поменяли».
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'values' => ['present', 'array'],
            'values.*.sectionId' => ['required', 'integer'],
            'values.*.operation' => ['required', Rule::enum(ProductivityOperation::class)],
            // На это число делят: дробное не принимается, ноль — только у
            // пошива доп. участка (проверка ниже).
            'values.*.value' => ['required', 'integer', 'min:0'],
            'finishing' => ['sometimes', 'array:enabled,days'],
            'finishing.enabled' => ['required_with:finishing', 'boolean'],
            'finishing.days' => ['required_with:finishing', 'numeric', 'min:0', 'max:365']
        ]);

        $sections = $this->departments->workingSections()->keyBy('id');
        $changed = 0;
        $finishing = $data['finishing'] ?? $this->finishing->current();

        foreach ($data['values'] as $line) {
            $section = $sections->get($line['sectionId']);
            $operation = ProductivityOperation::from($line['operation']);

            // Участок не рабочий или операция ему не задаётся — это не ввод
            // человека, а подделанный запрос: молча писать такое нельзя.
            if ($section === null || ! in_array($operation, $this->productivity->operationsOf($section), true)) {
                return back()->withErrors([
                    'values' => 'Такой участок или операция не планируются — обновите страницу'
                ]);
            }

            if ($finishing['enabled'] && $operation !== ProductivityOperation::Sewing) continue;

            if ((int) $line['value'] === 0 && ! $this->productivity->allowsZero($section, $operation)) {
                return back()->withErrors([
                    'values' => 'Ноль можно поставить только пошиву доп. участка — у остальных значение больше нуля'
                ]);
            }

            if ($this->productivity->actual($section, $operation)?->productivity === (int) $line['value']) {
                continue;
            }

            $this->productivity->set($section, $operation, (int) $line['value']);
            $changed++;
        }

        if (isset($data['finishing'])) {
            $changed += (int) $this->finishing->set((bool) $finishing['enabled'], (float) $finishing['days'], $request->user());
        }

        return back()->with('status', $changed === 0
            ? 'Ничего не изменилось'
            : "Сохранено значений: {$changed}" . (isset($data['finishing'])
                ? '. Чтобы применить настройки, откройте «Заказы на разбор» и нажмите «Внести заказы в план».'
                : ''));
    }

    /**
     * Участки по цехам, у каждого — свои операции с действующим значением.
     *
     * @param  Collection<int, WorkshopSection>  $sections
     * @return array<int, array<string, mixed>>
     */
    private function workshops(Collection $sections): array
    {
        return $sections
            ->groupBy('workshop_id')
            ->map(fn (Collection $group) => [
                'id' => $group->first()->workshop->id,
                'name' => $group->first()->workshop->name,
                'sections' => $group->map(fn (WorkshopSection $section) => [
                    'id' => $section->id,
                    'name' => $section->name,
                    'shortName' => $section->short_name,
                    'schedule' => $section->schedule->label(),
                    'operations' => $this->operations($section)
                ])->values()->all()
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function operations(WorkshopSection $section): array
    {
        $rows = [];

        foreach ($this->productivity->operationsOf($section) as $operation) {
            $actual = $this->productivity->actual($section, $operation);

            $rows[] = [
                'code' => $operation->value,
                'label' => $operation->label(),
                'unit' => $operation === ProductivityOperation::Sewing
                    ? $section->productivity_unit->label()
                    : $this->productivity->measureOf($operation)->label(),
                'value' => $actual?->productivity,
                'zeroAllowed' => $this->productivity->allowsZero($section, $operation),
                'updatedAt' => $actual?->updated_head_production_at?->format('Y-m-d')
            ];
        }

        return $rows;
    }

    /**
     * Сколько величин ещё не задано: пока их больше нуля, план не собрать.
     *
     * @param  Collection<int, WorkshopSection>  $sections
     */
    private function missing(Collection $sections): int
    {
        $missing = 0;
        $finishing = $this->finishing->current();

        foreach ($sections as $section) {
            foreach ($this->productivity->operationsOf($section) as $operation) {
                if ($finishing['enabled'] && $operation !== ProductivityOperation::Sewing) continue;
                $missing += $this->productivity->actual($section, $operation) === null ? 1 : 0;
            }
        }

        return $missing;
    }
}
