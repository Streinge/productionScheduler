<?php

namespace App\Support\Planning;

use App\Enums\RoleCode;
use App\Models\PlanCoordinator;
use App\Models\ProductionPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Вариант плана — предложение менеджера, сохранённое ссылкой (п. 5 задания).
 *
 * Вариант не трогает действующий план: он живёт отдельной версией с
 * `is_current = false`, а превращается в действующий только рукой начальника
 * производства (п. 8 задания). Вместе с вариантом заводится список тех, кто
 * должен с ним согласиться.
 */
final class PlanVariants
{
    public function __construct(private readonly CurrentPlan $current) {}

    /**
     * Сохранить вариант и завести под него список согласующих.
     *
     * @param  array<string, array<string, mixed>>  $contents
     */
    public function store(array $contents, User $author): ProductionPlan
    {
        return DB::transaction(function () use ($contents, $author) {
            $plan = new ProductionPlan([
                'plan_title' => "Вариант {$author->name} от " . now()->format('d.m.Y H:i'),
                'contents_plan' => $contents,
                // С какой версии снят вариант: вариантов от одной базы бывает
                // несколько, и по дате их не различить.
                'base_plan_id' => $this->current->version()?->id
            ]);

            $plan->user_id = $author->id;
            $plan->is_current = false;
            $plan->save();

            $this->inviteCoordinators($plan, $author);

            return $plan;
        });
    }

    /**
     * Список согласующих — снимок состава на момент сохранения варианта.
     *
     * Снимок, а не проверка ролей на лету: менеджер, заведённый в середине,
     * иначе обнулял бы уже собранные отметки, а уволенный не дал бы
     * согласованию завершиться никогда.
     *
     * Автор отмечен сразу: вариант его, спрашивать его согласия не у кого.
     * Начальник производства в список не попадает — его решение это не
     * отметка, а утверждение плана целиком.
     */
    private function inviteCoordinators(ProductionPlan $plan, User $author): void
    {
        foreach ($this->salesPeople() as $person) {
            $row = new PlanCoordinator([
                'production_plan_id' => $plan->id,
                'user_id' => $person->id
            ]);

            if ($person->is($author)) {
                $this->mark($row, $author);
            }

            $row->save();
        }
    }

    /**
     * Отметка согласия: своя либо НОПа за менеджера. Кто поставил —
     * записывается; повторная отметка время первой не переписывает.
     */
    public function mark(PlanCoordinator $row, User $by): void
    {
        if ($row->approved_at !== null) {
            return;
        }

        $row->approved_at = now();
        $row->marked_by_id = $by->id;
        $row->save();
    }

    /**
     * @return EloquentCollection<int, User>
     */
    private function salesPeople(): EloquentCollection
    {
        return User::query()
            ->whereHas('role', fn ($query) => $query->whereIn(
                'code',
                array_map(fn (RoleCode $code) => $code->value, RoleCode::sales())
            ))
            ->orderBy('name')
            ->get();
    }
}
