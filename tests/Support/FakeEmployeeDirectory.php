<?php

namespace Tests\Support;

use App\Support\Seamstresses\EmployeeDirectory;
use App\Support\Seamstresses\OneCEmployee;

class FakeEmployeeDirectory implements EmployeeDirectory
{
    /** @var OneCEmployee[] */
    public array $employees = [];

    public function add(string $ref, string $name, ?string $position = 'Швея'): void
    {
        $this->employees[] = new OneCEmployee($ref, $name, $position);
    }

    public function all(): array
    {
        return $this->employees;
    }
}
