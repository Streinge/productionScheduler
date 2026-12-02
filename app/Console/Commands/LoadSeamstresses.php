<?php

namespace App\Console\Commands;

use App\Support\Seamstresses\SeamstressLoader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('seamstresses:load')]
#[Description('Загружает сотрудников из 1С в список швей')]
class LoadSeamstresses extends Command
{
    public function handle(SeamstressLoader $loader): int
    {
        $result = $loader->load();

        $this->info("Новых: {$result['created']}, обновлено: {$result['updated']}");

        return self::SUCCESS;
    }
}
