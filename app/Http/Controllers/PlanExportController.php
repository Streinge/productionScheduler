<?php

namespace App\Http\Controllers;

use App\Models\ProductionPlan;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\Export\SectionScheduleRows;
use App\Support\Export\SectionScheduleSheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Выгрузка действующего плана одного участка для начальника цеха (пункт J):
 * PDF или XLSX. Только НПР и директор (решение пользователя 2026-09-27) —
 * лист начальнику цеха отдаёт начальник производства.
 */
class PlanExportController extends Controller
{
    private const CONTENT_TYPES = [
        'pdf' => 'application/pdf',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public function download(
        WorkshopSection $section,
        string $format,
        DepartmentMap $departments,
        SectionScheduleRows $rows,
        SectionScheduleSheet $sheet
    ): StreamedResponse {
        // Только рабочие участки: пять пошивных, вышивка и логотипы.
        abort_unless($departments->workingSections()->contains('id', $section->id), 404);

        $plan = ProductionPlan::query()->where('is_current', true)->first();

        abort_if($plan === null, 404, 'Действующего плана нет');

        $plan->contents_plan = app(\App\Support\Planning\PlanRollover::class)->apply($plan->contents_plan);

        $section->loadMissing('workshop');
        $date = ($plan->approved_at ?? $plan->created_at)->format('d.m.Y');
        $book = $sheet->build(
            "{$section->workshop->name} — {$section->name}. План на {$date}",
            $rows->of($plan, $section)
        );

        $content = $format === 'pdf' ? $sheet->pdf($book) : $sheet->xlsx($book);

        // Имя с кириллицей: streamDownload сам добавит латинский запасной
        // вариант для браузеров, которые не понимают UTF-8 в имени файла.
        return response()->streamDownload(
            function () use ($content) {
                echo $content;
            },
            "План {$section->workshop->name} {$section->name} {$date}.{$format}",
            ['Content-Type' => self::CONTENT_TYPES[$format]]
        );
    }
}
