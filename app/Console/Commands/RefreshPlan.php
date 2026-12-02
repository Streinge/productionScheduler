<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use App\Models\ProductionPlan;

#[Signature('plan:refresh')]
#[Description('Выводит в консоль информацию о действующем плане')]
class RefreshPlan extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $plan = ProductionPlan::where('is_current', true)->first();

        if ($plan === null) {
            $this->error('Действующий план не найден');

            return self::FAILURE;
        }

        $this->info("План #{$plan->id}: {$plan->plan_title}");
        $this->info('Заказов в плане: ' . count($plan->contents_plan));
        $this->newLine();

        $this->info(json_encode(
            $plan->contents_plan,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));

        return self::SUCCESS;
    }
}
