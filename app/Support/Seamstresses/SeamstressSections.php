<?php

namespace App\Support\Seamstresses;

use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use Illuminate\Support\Collection;

final class SeamstressSections
{
    public function __construct(private readonly DepartmentMap $departments) {}

    /**
     * Пошивные участки и участок вышивки (вышивальщица — решение пользователя
     * 2026-10-02), в порядке диаграммы.
     *
     * @return Collection<int, WorkshopSection>
     */
    public function all(): Collection
    {
        $ids = $this->departments->sewingSections()->pluck('id')
            ->push($this->embroidery()->id);

        return $this->departments->workingSections()
            ->filter(fn (WorkshopSection $section) => $ids->contains($section->id))
            ->values();
    }

    public function embroidery(): WorkshopSection
    {
        return $this->departments->sectionOf(DepartmentMap::EMBROIDERY_TARGET);
    }
}
