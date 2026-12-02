<?php

namespace App\Support\Planning;

use App\Enums\ProductivityMode;
use App\Models\Setting;
use App\Models\User;

final class ProductivityModeSetting
{
    private const KEY = 'productivity_mode';

    public function current(): ProductivityMode
    {
        $value = Setting::query()->where('key', self::KEY)->value('value');

        return ProductivityMode::tryFrom((string) $value) ?? ProductivityMode::Average;
    }

    public function set(ProductivityMode $mode, User $user): void
    {
        $setting = Setting::query()->where('key', self::KEY)->first() ?? new Setting();
        $setting->key = self::KEY;
        $setting->value = $mode->value;
        $setting->updatedBy()->associate($user);
        $setting->save();
    }

    public function record(): ?Setting
    {
        return Setting::query()->with('updatedBy')->where('key', self::KEY)->first();
    }
}
