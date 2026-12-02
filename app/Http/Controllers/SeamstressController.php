<?php

namespace App\Http\Controllers;

use App\Enums\WorkshopSectionSchedule;
use App\Models\Seamstress;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressLoader;
use App\Support\Seamstresses\SeamstressSections;
use App\Support\Seamstresses\TimesheetFiller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SeamstressController extends Controller
{
    public function __construct(
        private readonly SeamstressSections $sections,
        private readonly TimesheetFiller $filler
    ) {}

    public function show(): Response
    {
        return Inertia::render('Seamstresses', [
            'seamstresses' => Seamstress::query()
                ->orderBy('name')
                ->get()
                ->filter(fn (Seamstress $seamstress) => self::isSewingPosition($seamstress->position))
                ->map(fn (Seamstress $seamstress) => [
                    'id' => $seamstress->id,
                    'name' => $seamstress->name,
                    'position' => $seamstress->position,
                    // Заведена вручную, не из 1С: ФИО правится, швею можно удалить.
                    'isManual' => $seamstress->onec_ref === null,
                    'sectionId' => $seamstress->workshop_section_id,
                    'monthlySalary' => $seamstress->monthly_salary,
                    'schedule' => $seamstress->schedule?->value,
                    'anchor' => $seamstress->schedule_anchor_date?->format('Y-m-d')
                ])
                ->values()
                ->all(),
            'sections' => $this->sections->all()
                ->map(fn (WorkshopSection $section) => [
                    'id' => $section->id,
                    'name' => $section->workshop->name.' — '.$section->name
                ])
                ->values()
                ->all(),
            'embroiderySectionId' => $this->sections->embroidery()->id,
            'schedules' => collect(WorkshopSectionSchedule::cases())
                ->map(fn (WorkshopSectionSchedule $schedule) => [
                    'value' => $schedule->value,
                    'label' => $schedule->label()
                ])
                ->all()
        ]);
    }

    /**
     * Из 1С загружаются все сотрудники, а в списке — только швеи и
     * вышивальщицы: должность пустая, содержит «шве» или «вышивал» (решение
     * пользователя 2026-10-03). Сравнение — в PHP: SQLite не переводит
     * кириллицу в нижний регистр.
     */
    public static function isSewingPosition(?string $position): bool
    {
        $position = mb_strtolower(trim((string) $position));

        return $position === ''
            || str_contains($position, 'шве')
            || str_contains($position, 'вышивал');
    }

    public function load(SeamstressLoader $loader): RedirectResponse
    {
        $result = $loader->load();

        return back()->with('status', "Загружено из 1С: новых {$result['created']}, обновлено {$result['updated']}");
    }

    /**
     * Швея, которой нет в 1С, — заводится вручную (решение пользователя
     * 2026-10-03). Если она потом появится в 1С, загрузка заведёт вторую:
     * связывать их приложение не пытается.
     */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'position' => ['nullable', 'string', 'max:255']
        ], [
            'name.required' => 'Укажите ФИО'
        ]);

        if (! self::isSewingPosition($data['position'] ?? null)) {
            return back()->withErrors([
                'position' => 'Должность — пустая или со словом «швея» / «вышивальщица»: иначе швеи не будет в списке'
            ]);
        }

        $seamstress = new Seamstress();
        $seamstress->name = trim($data['name']);
        $seamstress->position = ($data['position'] ?? null) === null ? null : trim($data['position']);
        $seamstress->save();

        return back()->with('status', "Добавлена: {$seamstress->name}. Назначьте ей участок, зарплату и график");
    }

    /** Удалить можно только швею, заведённую вручную; табель уходит вместе с ней. */
    public function destroy(Seamstress $seamstress): RedirectResponse
    {
        if ($seamstress->onec_ref !== null) {
            return back()->withErrors(['delete' => 'Швею из 1С удалить нельзя — снимите её с участка']);
        }

        $seamstress->delete();

        return back()->with('status', "Удалена: {$seamstress->name}");
    }

    public function update(Request $request, Seamstress $seamstress): RedirectResponse
    {
        $embroideryId = $this->sections->embroidery()->id;
        $embroiderer = (int) $request->input('sectionId') === $embroideryId;

        $data = $request->validate([
            'sectionId' => ['nullable', 'integer', Rule::in($this->sections->all()->pluck('id')->all())],
            'monthlySalary' => [
                'nullable',
                Rule::requiredIf($request->filled('sectionId') && ! $embroiderer),
                'numeric',
                'gt:0',
                'max:99999999'
            ],
            'schedule' => ['nullable', 'required_with:sectionId', Rule::enum(WorkshopSectionSchedule::class)],
            'anchor' => [
                'nullable',
                Rule::requiredIf($request->input('schedule') === WorkshopSectionSchedule::TwoByTwo->value),
                'date_format:Y-m-d'
            ],
            // ФИО правится только у швеи, заведённой вручную: у швеи из 1С оно из 1С.
            'name' => [Rule::requiredIf($seamstress->onec_ref === null && $request->has('name')), 'nullable', 'string', 'max:255']
        ], [
            'name.required' => 'Укажите ФИО',
            'sectionId.in' => 'Такого участка нет — обновите страницу',
            'monthlySalary.required' => 'Укажите зарплату в месяц',
            'monthlySalary.gt' => 'Зарплата должна быть больше нуля',
            'schedule.required_with' => 'Укажите график',
            'anchor.required' => 'Для графика 2/2 укажите первый рабочий день'
        ]);

        $schedule = isset($data['schedule']) ? WorkshopSectionSchedule::from($data['schedule']) : null;

        $seamstress->fill([
            'workshop_section_id' => $data['sectionId'] ?? null,
            'monthly_salary' => $embroiderer ? null : ($data['monthlySalary'] ?? null),
            'schedule' => $schedule,
            'schedule_anchor_date' => $schedule === WorkshopSectionSchedule::TwoByTwo ? $data['anchor'] : null
        ])->save();

        if ($seamstress->onec_ref === null && ($data['name'] ?? null) !== null) {
            $seamstress->name = trim($data['name']);
            $seamstress->save();
        }

        $seamstress->load('workshopSection.workshop');
        $this->filler->fillUntil($this->filler->horizon(), collect([$seamstress]));

        return back()->with('status', "Сохранено: {$seamstress->name}");
    }
}
