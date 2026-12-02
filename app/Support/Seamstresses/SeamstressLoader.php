<?php

namespace App\Support\Seamstresses;

use App\Models\Seamstress;

final class SeamstressLoader
{
    public function __construct(private readonly EmployeeDirectory $directory) {}

    /**
     * @return array{created: int, updated: int}
     */
    public function load(): array
    {
        $existing = Seamstress::query()->get()->keyBy('onec_ref');
        $created = 0;
        $updated = 0;

        foreach ($this->directory->all() as $employee) {
            $seamstress = $existing->get($employee->ref) ?? new Seamstress();
            $seamstress->onec_ref = $employee->ref;
            $seamstress->name = $employee->name;
            $seamstress->position = $employee->position;

            if (! $seamstress->exists) {
                $seamstress->save();
                $created++;
                continue;
            }

            if ($seamstress->isDirty()) {
                $seamstress->save();
                $updated++;
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }
}
