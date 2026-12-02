<?php

namespace App\Support\Maintenance;

use App\Models\OneCDepartmentWrite;
use App\Models\ProductionPlan;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PlanVersionPruner
{
    /**
     * @return Collection<int, ProductionPlan>
     */
    public function candidates(int $months): Collection
    {
        return ProductionPlan::query()
            ->whereNull('approved_at')
            ->where('is_current', false)
            ->where('created_at', '<', now()->subMonths($months))
            ->orderBy('id')
            ->get(['id', 'base_plan_id', 'created_at']);
    }

    public function prune(int $months): int
    {
        $deleted = 0;

        foreach ($this->candidates($months) as $candidate) {
            DB::transaction(function () use ($candidate, &$deleted) {
                $plan = ProductionPlan::query()->find($candidate->id);

                ProductionPlan::query()
                    ->where('base_plan_id', $plan->id)
                    ->update(['base_plan_id' => $plan->base_plan_id]);

                OneCDepartmentWrite::query()->where('production_plan_id', $plan->id)->delete();

                $plan->delete();
                $deleted++;
            });
        }

        return $deleted;
    }
}
