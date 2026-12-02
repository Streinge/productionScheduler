<?php

namespace App\Http\Controllers;

use App\Models\PlanCoordinator;
use App\Models\ProductionPlan;
use Inertia\Inertia;
use Inertia\Response;

/**
 * История согласованных изменений (пункт 8 задания).
 *
 * Решение пользователя 2026-09-24: сюда попадают только варианты, утверждённые
 * полностью — с отметками согласующих и утверждением начальника производства.
 * Обычное сохранение плана начальником производства согласующих не имеет и
 * историей согласований не считается. Смотрят все, кто видит диаграмму.
 */
class PlanHistoryController extends Controller
{
    public function show(): Response
    {
        $variants = ProductionPlan::query()
            ->whereNotNull('approved_at')
            ->whereHas('coordinators')
            ->with(['author', 'approver', 'coordinators.coordinator', 'coordinators.markedBy'])
            ->orderByDesc('approved_at')
            ->get();

        return Inertia::render('PlanHistory', [
            'variants' => $variants->map(fn (ProductionPlan $variant) => [
                'id' => $variant->id,
                'title' => $variant->plan_title,
                'authorName' => $variant->author?->name,
                'createdAt' => $variant->created_at?->format('d.m.Y H:i'),
                'approverName' => $variant->approver?->name,
                'approvedAt' => $variant->approved_at->format('d.m.Y H:i'),
                'isCurrent' => (bool) $variant->is_current,
                'url' => route('plan.variant.show', $variant),
                'coordinators' => $variant->coordinators
                    ->map(fn (PlanCoordinator $row) => [
                        'name' => $row->coordinator->name,
                        'agreedAt' => $row->approved_at?->format('d.m.Y H:i'),
                        'markedByName' => $row->isMarkedByOther() ? $row->markedBy?->name : null
                    ])
                    ->values()
                    ->all()
            ])->all()
        ]);
    }
}
