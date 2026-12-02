<?php

namespace App\Support\Seamstresses;

use App\Support\Import\OneC\MsSqlOrderSource;
use App\Support\Import\OneC\OneCValue;
use Illuminate\Support\Facades\DB;

final class MsSqlEmployeeDirectory implements EmployeeDirectory
{
    public function all(): array
    {
        $rows = DB::connection(MsSqlOrderSource::CONNECTION)->select(
            "select employee._IDRRef as ref,
                employee._Description as name,
                position._Description as position
            from _Reference340 as employee
            left join _Reference135 as position on position._IDRRef = employee._Fld5193RRef
            where employee._Folder = 0x01"
        );

        $employees = [];

        foreach ($rows as $row) {
            $employees[] = new OneCEmployee(
                OneCValue::guid($row->ref),
                OneCValue::text($row->name),
                $row->position === null ? null : OneCValue::text($row->position)
            );
        }

        return $employees;
    }
}
