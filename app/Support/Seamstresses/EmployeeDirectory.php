<?php

namespace App\Support\Seamstresses;

interface EmployeeDirectory
{
    /**
     * @return OneCEmployee[]
     */
    public function all(): array;
}
