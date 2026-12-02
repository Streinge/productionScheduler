<?php

namespace App\Http\Controllers;

use App\Models\Seamstress;
use App\Models\SeamstressTimesheetDay;
use App\Models\WorkshopSection;
use App\Support\Seamstresses\SeamstressSections;
use App\Support\Seamstresses\SeamstressShifts;
use App\Support\Seamstresses\TimesheetFiller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TimesheetController extends Controller
{
    public function __construct(
        private readonly SeamstressSections $sections,
        private readonly TimesheetFiller $filler
    ) {}

    public function show(Request $request): Response
    {
        $sections = $this->sections->all();
        $section = $sections->firstWhere('id', (int) $request->query('section')) ?? $sections->first();

        $this->filler->extend();

        $from = now()->toImmutable()->startOfDay();
        $to = $this->filler->horizon();

        $range = [$from->format('Y-m-d'), $to->format('Y-m-d')];

        // На участке — швеи с этим базовым участком и те, кого сюда перевели
        // хоть на один день табеля (решение пользователя 2026-10-03).
        $seamstresses = Seamstress::query()
            ->where(fn ($query) => $query
                ->where('workshop_section_id', $section?->id)
                ->orWhereHas('timesheetDays', fn ($days) => $days
                    ->whereBetween('work_date', $range)
                    ->where('workshop_section_id', $section?->id)))
            ->orderBy('name')
            ->with(['timesheetDays' => fn ($query) => $query->whereBetween('work_date', $range)])
            ->get();

        $shortNames = WorkshopSection::query()->pluck('short_name', 'id');

        return Inertia::render('Timesheet', [
            'sections' => $sections
                ->map(fn (WorkshopSection $item) => [
                    'id' => $item->id,
                    'name' => $item->workshop->name.' — '.$item->name
                ])
                ->values()
                ->all(),
            'sectionId' => $section?->id,
            // Куда можно перевести швею: пошивные участки этого же цеха.
            'transferSections' => $this->transferTargets($section)
                ->map(fn (WorkshopSection $item) => ['id' => $item->id, 'name' => $item->name])
                ->values()
                ->all(),
            'isEmbroidery' => $section !== null && $section->is($this->sections->embroidery()),
            'dates' => $this->dates($from, $to),
            'seamstresses' => $seamstresses
                ->map(fn (Seamstress $seamstress) => [
                    'id' => $seamstress->id,
                    'name' => $seamstress->name,
                    'isHome' => $seamstress->workshop_section_id === $section?->id,
                    // Дни на этом участке — их правят здесь.
                    'days' => $seamstress->timesheetDays
                        ->filter(fn (SeamstressTimesheetDay $day) => $this->sectionOfDay($seamstress, $day) === $section?->id)
                        ->mapWithKeys(fn (SeamstressTimesheetDay $day) => [
                            $day->work_date => $day->amount
                        ])
                        ->all(),
                    // Дни на другом участке — короткое имя участка.
                    'away' => $seamstress->timesheetDays
                        ->reject(fn (SeamstressTimesheetDay $day) => $this->sectionOfDay($seamstress, $day) === $section?->id)
                        ->mapWithKeys(fn (SeamstressTimesheetDay $day) => [
                            $day->work_date => $shortNames[$this->sectionOfDay($seamstress, $day)] ?? ''
                        ])
                        ->all()
                ])
                ->values()
                ->all()
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'cells' => ['required', 'array'],
            'cells.*.seamstressId' => [
                'required',
                'integer',
                Rule::exists('seamstresses', 'id')->whereNotNull('workshop_section_id')
            ],
            'cells.*.date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'cells.*.amount' => ['required', 'numeric', 'min:0', 'max:99999999']
        ], [
            'cells.*.amount.min' => 'Сумма не может быть меньше нуля',
            'cells.*.date.after_or_equal' => 'Прошедшие дни табеля не правятся',
            'cells.*.seamstressId.exists' => 'Швея не распределена на участок — обновите страницу'
        ]);

        $embroiderers = Seamstress::query()
            ->whereIn('id', array_column($data['cells'], 'seamstressId'))
            ->with('workshopSection.workshop')
            ->get()
            ->filter(fn (Seamstress $seamstress) => SeamstressShifts::isEmbroiderer($seamstress))
            ->pluck('id')
            ->all();

        foreach ($data['cells'] as $index => $cell) {
            if (in_array($cell['seamstressId'], $embroiderers, true) && ! in_array((float) $cell['amount'], [0.0, 1.0], true)) {
                return back()->withErrors([
                    "cells.{$index}.amount" => 'У вышивальщицы в табеле только отметка смены'
                ]);
            }
        }

        DB::transaction(function () use ($data) {
            foreach ($data['cells'] as $cell) {
                $day = SeamstressTimesheetDay::query()->firstOrNew([
                    'seamstress_id' => $cell['seamstressId'],
                    'work_date' => $cell['date']
                ]);
                $day->seamstress_id = $cell['seamstressId'];
                $day->work_date = $cell['date'];
                $day->amount = $cell['amount'];
                $day->save();
            }
        });

        return back()->with('status', 'Табель сохранён, изменено ячеек: '.count($data['cells']));
    }

    /**
     * Перевод швеи с даты на другой участок своего цеха (решение пользователя
     * 2026-10-03): этот день и все следующие до конца табеля — на новом
     * участке; дни, которые табель допишет потом, — тоже. Перевод на базовый
     * участок возвращает швею домой.
     */
    public function transfer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'seamstressId' => ['required', 'integer', Rule::exists('seamstresses', 'id')->whereNotNull('workshop_section_id')],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'sectionId' => ['required', 'integer']
        ], [
            'date.after_or_equal' => 'Перевести можно с сегодняшнего дня или позже',
            'seamstressId.exists' => 'Швея не распределена на участок — обновите страницу'
        ]);

        $seamstress = Seamstress::query()->with('workshopSection.workshop')->findOrFail($data['seamstressId']);

        if (! $this->transferTargets($seamstress->workshopSection)->contains('id', $data['sectionId'])) {
            return back()->withErrors(['transfer' => 'Перевести можно только на пошивной участок своего цеха']);
        }

        $this->filler->fillUntil($this->filler->horizon(), collect([$seamstress]));

        $section = (int) $data['sectionId'] === $seamstress->workshop_section_id ? null : (int) $data['sectionId'];

        $seamstress->timesheetDays()
            ->where('work_date', '>=', $data['date'])
            ->update(['workshop_section_id' => $section]);

        $target = WorkshopSection::query()->findOrFail($data['sectionId']);

        return back()->with('status', "{$seamstress->name}: с {$data['date']} — {$target->name}");
    }

    private function sectionOfDay(Seamstress $seamstress, SeamstressTimesheetDay $day): ?int
    {
        return $day->workshop_section_id ?? $seamstress->workshop_section_id;
    }

    /**
     * Пошивные участки цеха, к которому относится участок. У вышивки
     * переводов нет: вышивальщица одна.
     *
     * @return Collection<int, WorkshopSection>
     */
    private function transferTargets(?WorkshopSection $section): Collection
    {
        if ($section === null || $section->is($this->sections->embroidery())) {
            return collect();
        }

        return $this->sections->all()
            ->filter(fn (WorkshopSection $item) => $item->workshop_id === $section->workshop_id
                && ! $item->is($this->sections->embroidery()))
            ->values();
    }

    /**
     * @return string[]
     */
    private function dates(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $dates = [];

        for ($date = $from; $date->lte($to); $date = $date->addDay()) {
            $dates[] = $date->format('Y-m-d');
        }

        return $dates;
    }
}
