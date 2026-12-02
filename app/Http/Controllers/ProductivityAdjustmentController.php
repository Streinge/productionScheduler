<?php

namespace App\Http\Controllers;

use App\Enums\ProductivityOperation;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionProductivityAdjustment;
use App\Support\DepartmentMap;
use App\Support\Planning\ProductivityAdjustments;
use App\Support\Planning\SectionProductivity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Панель директора: поправка в процентах к производительности пошива каждого
 * рабочего участка.
 *
 * Поправка действует при следующей сборке плана — так же, как новая
 * производительность участка: план это документ, и задним числом он не
 * пересчитывается.
 */
class ProductivityAdjustmentController extends Controller
{
    public function __construct(
        private readonly DepartmentMap $departments,
        private readonly ProductivityAdjustments $adjustments,
        private readonly SectionProductivity $productivity
    ) {}

    public function show(): Response
    {
        return Inertia::render('ProductivityAdjustments', [
            'workshops' => $this->workshops($this->departments->workingSections()),
            'limits' => [
                'min' => ProductivityAdjustments::MIN_PERCENT,
                'max' => ProductivityAdjustments::MAX_PERCENT
            ]
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'values' => ['present', 'array'],
            'values.*.sectionId' => ['required', 'integer'],
            'values.*.percent' => [
                'required',
                'numeric',
                'decimal:0,2',
                'between:' . ProductivityAdjustments::MIN_PERCENT . ',' . ProductivityAdjustments::MAX_PERCENT
            ]
        ]);

        $sections = $this->departments->workingSections()->keyBy('id');

        // Сначала проверяем всё, потом пишем: подделанная строка в середине
        // списка не должна оставить половину поправок записанной.
        foreach ($data['values'] as $line) {
            if (! $sections->has($line['sectionId'])) {
                return back()->withErrors([
                    'values' => 'Такой участок не планируется — обновите страницу'
                ]);
            }
        }

        $changed = 0;

        foreach ($data['values'] as $line) {
            $written = $this->adjustments->set(
                $sections->get($line['sectionId']),
                (float) $line['percent'],
                $request->user()
            );

            $changed += $written ? 1 : 0;
        }

        return back()->with('status', $changed === 0
            ? 'Ничего не изменилось'
            : "Сохранено поправок: {$changed}. Они войдут в план при следующей сборке");
    }

    /**
     * Участки по цехам: действующая поправка, кто и когда её поставил, и
     * производительность пошива до и после поправки — чтобы было видно, что
     * именно меняет процент.
     *
     * @param  Collection<int, WorkshopSection>  $sections
     * @return array<int, array<string, mixed>>
     */
    private function workshops(Collection $sections): array
    {
        $actual = WorkshopSectionProductivityAdjustment::query()
            ->with('enteredBy')
            ->where('is_actual', true)
            ->get()
            ->keyBy('workshop_section_id');

        return $sections
            ->groupBy('workshop_id')
            ->map(fn (Collection $group) => [
                'id' => $group->first()->workshop->id,
                'name' => $group->first()->workshop->name,
                'sections' => $group->map(function (WorkshopSection $section) use ($actual) {
                    $adjustment = $actual->get($section->id);

                    return [
                        'id' => $section->id,
                        'name' => $section->name,
                        'shortName' => $section->short_name,
                        'unit' => $section->productivity_unit->label(),
                        'productivity' => $this->productivity
                            ->actual($section, ProductivityOperation::Sewing)
                            ?->productivity,
                        'percent' => $adjustment === null ? 0.0 : (float) $adjustment->percent,
                        'enteredBy' => $adjustment?->enteredBy?->name,
                        'enteredAt' => $adjustment?->created_at?->format('Y-m-d')
                    ];
                })->values()->all()
            ])
            ->values()
            ->all();
    }
}
