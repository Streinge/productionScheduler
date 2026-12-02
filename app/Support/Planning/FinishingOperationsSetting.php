<?php

namespace App\Support\Planning;

use App\Models\Setting;
use App\Models\User;

final class FinishingOperationsSetting
{
    private const KEY = 'finishing_operations';

    /** @return array{enabled: bool, days: float} */
    public function current(): array
    {
        $data = json_decode(Setting::query()->where('key', self::KEY)->value('value') ?? '{}', true);
        return ['enabled' => (bool) ($data['enabled'] ?? false), 'days' => (float) ($data['days'] ?? 1)];
    }

    public function set(bool $enabled, float $days, User $user): bool
    {
        $data = ['enabled' => $enabled, 'days' => $days];
        if ($this->current() === $data) return false;
        $setting = Setting::query()->where('key', self::KEY)->first() ?? new Setting();
        $setting->key = self::KEY;
        $setting->value = json_encode($data);
        $setting->updatedBy()->associate($user);
        $setting->save();
        return true;
    }
}
