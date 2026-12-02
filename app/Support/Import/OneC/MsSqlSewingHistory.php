<?php

namespace App\Support\Import\OneC;

use App\Support\Import\SewingHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class MsSqlSewingHistory implements SewingHistory
{
    /**
     * Любой размер артикула: цена пошива привязана к артикулу, а размеры — это
     * разные элементы номенклатуры с одним артикулом.
     */
    public function lastExecutedAt(string $sku, string $exceptNumber, int $exceptYear): ?CarbonImmutable
    {
        $row = DB::connection(MsSqlOrderSource::CONNECTION)->selectOne(
            "select max(doc._Date_Time) as last_at
            from _Document503 as doc
            join _Document503_VT9683 as product on product._Document503_IDRRef = doc._IDRRef
            join _Reference242 as nomenclature on nomenclature._IDRRef = product._Fld9685RRef
            where doc._Marked = 0x00
              and doc._Posted = 0x01
              and doc._Fld39091 = 0x01
              and rtrim(nomenclature._Fld4080) = ?
              and not (doc._Number = ? and doc._Date_Time >= ? and doc._Date_Time < ?)",
            [
                $sku,
                $exceptNumber,
                OneCValue::stamp(CarbonImmutable::create($exceptYear, 1, 1)->startOfDay()),
                OneCValue::stamp(CarbonImmutable::create($exceptYear + 1, 1, 1)->startOfDay())
            ]
        );

        return OneCValue::date($row?->last_at);
    }

    public function minSewingCost(string $sku): ?float
    {
        $row = DB::connection(MsSqlOrderSource::CONNECTION)->selectOne(
            "select min(_Fld39046) as cost
            from _Reference242
            where _Marked = 0x00
              and _Fld39046 > 0
              and rtrim(_Fld4080) = ?",
            [$sku]
        );

        return $row?->cost === null ? null : (float) $row->cost;
    }
}
