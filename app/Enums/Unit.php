<?php

namespace App\Enums;

enum Unit: string
{
    case Piece = 'piece';
    case Meter = 'meter';
    case Set = 'set';

    public function label(): string
    {
        return match($this) {
            self::Piece => 'шт',
            self::Meter => 'м',
            self::Set => 'комп'
        };
    } 
}