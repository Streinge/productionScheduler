<?php

namespace App\Casts;

use App\Support\PostSewingTime;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

final class AsPostSewingTime implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): PostSewingTime
    {
        return $value === null
            ? PostSewingTime::empty()
            : PostSewingTime::fromArray(json_decode($value, true));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $time = $value instanceof PostSewingTime ? $value : PostSewingTime::fromArray($value);

        return json_encode($time->toArray());
    }
}
