<?php

namespace App\Support\Maintenance;

use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

final class LoginHousekeeping
{
    public const COMMANDS = ['plans:prune', 'logs:prune', 'orders:check-review'];

    private const KEY = 'housekeeping_ran_on';

    public function runOncePerDay(): void
    {
        $today = now()->format('Y-m-d');
        $setting = Setting::query()->where('key', self::KEY)->first() ?? new Setting();

        if ($setting->value === $today) {
            return;
        }

        $setting->key = self::KEY;
        $setting->value = $today;
        $setting->save();

        $this->run();
    }

    public function run(): void
    {
        foreach (self::COMMANDS as $command) {
            try {
                Artisan::call($command);
            } catch (Throwable $exception) {
                Log::error("Фоновая задача при входе {$command} упала: {$exception->getMessage()}");
            }
        }
    }
}
