<?php

namespace App\Support\Exceptions;

use RuntimeException;

class OneCProductRefusedException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $needsCost = false)
    {
        parent::__construct($message);
    }
}
