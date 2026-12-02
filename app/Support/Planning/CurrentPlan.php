<?php

namespace App\Support\Planning;

use App\Models\ProductionPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Действующая версия плана.
 *
 * Действующий план ровно один: частичный уникальный индекс не даст завести
 * второй. Поэтому смена версии — всегда пара действий в одной транзакции:
 * прежнюю гасим, новую заводим. Между ними не должно быть мига, в котором
 * действующих планов ноль или два.
 *
 * Сохранение у начальника производства и есть утверждение — он никого не
 * спрашивает, — поэтому новая версия сразу получает `approved_at`.
 */
final class CurrentPlan
{
    public function version(): ?ProductionPlan
    {
        return ProductionPlan::where('is_current', true)->first();
    }

    /**
     * Сделать действующим уже сохранённый вариант (пункт 8 задания).
     *
     * Действующей становится именно эта строка, а не её копия: у варианта
     * есть ссылка, по которой его смотрели, и собранные отметки согласия —
     * копия оставила бы и то, и другое на версии, которая планом так и не
     * стала.
     */
    public function promote(ProductionPlan $variant, User $approver): ProductionPlan
    {
        return DB::transaction(function () use ($variant, $approver) {
            $previous = $this->version();

            if ($previous !== null && $previous->isNot($variant)) {
                $previous->is_current = false;
                $previous->save();
            }

            $variant->approved_at = now();
            $variant->approved_by_id = $approver->id;
            $variant->is_current = true;
            $variant->save();

            return $variant;
        });
    }

    /**
     * @param  array<string, array<string, mixed>>  $contents
     */
    public function replaceWith(array $contents, User $author, string $title): ProductionPlan
    {
        return DB::transaction(function () use ($contents, $author, $title) {
            $previous = $this->version();

            if ($previous !== null) {
                $previous->is_current = false;
                $previous->save();
            }

            $next = new ProductionPlan([
                'plan_title' => $title,
                'contents_plan' => $contents,
                // Заполняется всегда: NULL означает «первый план в истории».
                'base_plan_id' => $previous?->id
            ]);

            $next->user_id = $author->id;
            $next->approved_at = now();
            $next->approved_by_id = $author->id;
            $next->is_current = true;
            $next->save();

            return $next;
        });
    }
}
