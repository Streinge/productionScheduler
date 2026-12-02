<?php

namespace App\Support\Import\OneC;

use App\Support\Import\ProductionOrderSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MsSqlOrderSource implements ProductionOrderSource
{
    public const CONNECTION = 'onec';

    public const DESIRED_READY_AT_FIELD = '_Fld9674';

    private const WINDOW_FILTER = 'doc._Date_Time >= ?
              and doc._Date_Time < ?
              and doc._Marked = 0x00
              and doc._Posted = 0x01';

    private const EXECUTED_FILTER = '
              and doc._Fld39091 = 0x00';

    public function __construct(
        private readonly SourceOrderAssembler $assembler,
        private readonly bool $ignoreExecutedFlag = false
    ) {}

    private function filter(): string
    {
        return $this->ignoreExecutedFlag
            ? self::WINDOW_FILTER
            : self::WINDOW_FILTER . self::EXECUTED_FILTER;
    }

    /**
     * @return Collection<int, \App\Support\Import\SourceOrder>
     */
    public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->read($this->filter(), [OneCValue::stamp($from), OneCValue::stamp($to)]);
    }

    /**
     * @param  array<int, array{0: string, 1: int}>  $keys
     * @return Collection<int, \App\Support\Import\SourceOrder>
     */
    public function ordersByKeys(array $keys): Collection
    {
        if ($keys === []) {
            return new Collection();
        }

        [$filter, $bindings] = $this->keysFilter($keys);

        return $this->read($filter, $bindings);
    }

    /**
     * @param  string[]  $bindings
     * @return Collection<int, \App\Support\Import\SourceOrder>
     */
    private function read(string $filter, array $bindings): Collection
    {
        return $this->assembler->assemble(
            $this->select($this->headersQuery($filter), $bindings),
            $this->select($this->itemsQuery($filter), $bindings),
            $this->select($this->additionalWorksQuery($filter), $bindings)
        );
    }

    /**
     * Номер заказа уникален только внутри своего года, поэтому каждый ключ
     * превращается в пару «номер + границы года». Пометка удаления и
     * проведённость остаются в отборе: непроведённый документ для нас не заказ.
     *
     * @param  array<int, array{0: string, 1: int}>  $keys
     * @return array{0: string, 1: string[]}
     */
    private function keysFilter(array $keys): array
    {
        $conditions = [];
        $bindings = [];

        foreach ($keys as [$number, $year]) {
            $conditions[] = '(doc._Number = ? and doc._Date_Time >= ? and doc._Date_Time < ?)';

            $bindings[] = $number;
            $bindings[] = OneCValue::stamp(CarbonImmutable::create($year, 1, 1)->startOfDay());
            $bindings[] = OneCValue::stamp(CarbonImmutable::create($year + 1, 1, 1)->startOfDay());
        }

        return [
            "doc._Marked = 0x00
              and doc._Posted = 0x01
              and (" . implode(' or ', $conditions) . ')',
            $bindings
        ];
    }

    /**
     * @param  string[]  $window
     * @return object[]
     */
    private function select(string $query, array $window): array
    {
        return DB::connection(self::CONNECTION)->select($query, $window);
    }

    private function headersQuery(string $filter): string
    {
        $desiredReadyAt = self::DESIRED_READY_AT_FIELD;

        return "select
                doc._IDRRef as document_ref,
                doc._Number as order_number,
                doc._Date_Time as document_at,
                doc.{$desiredReadyAt} as desired_ready_at,
                doc._Fld39077 as approved_by_sales_head_at,
                doc._Fld39076 as approved_by_sales_head,
                doc._Fld39089 as is_sample,
                doc._Fld9678RRef as responsible_ref,
                doc._Fld39091 as is_executed,
                department._Description as department,
                counterparty._Description as counterparty,
                responsible._Description as responsible_name
            from _Document503 as doc
            left join _Reference281 as department on department._IDRRef = doc._Fld9679RRef
            left join _Reference198 as counterparty on counterparty._IDRRef = doc._Fld39085RRef
            left join _Reference286 as responsible on responsible._IDRRef = doc._Fld9678RRef
            where {$filter}
            order by doc._Date_Time, doc._Number";
    }

    private function itemsQuery(string $filter): string
    {
        return "select
                doc._IDRRef as document_ref,
                nomenclature._Description as nomenclature_name,
                nomenclature._Fld4080 as sku,
                nomenclature._Fld39046 as sewing_cost,
                nomenclature._Fld4097 as is_service,
                characteristic._Description as characteristic_name,
                product._Fld9689 as quantity,
                product._Fld9692RRef as specification_ref,
                specification._Description as specification_name,
                cast(specification._Fld39074 as nvarchar(max)) as specification_stitches
            from _Document503_VT9683 as product
            join _Document503 as doc on doc._IDRRef = product._Document503_IDRRef
            left join _Reference242 as nomenclature on nomenclature._IDRRef = product._Fld9685RRef
            left join _Reference407 as characteristic on characteristic._IDRRef = product._Fld9686RRef
            left join _Reference342 as specification on specification._IDRRef = product._Fld9692RRef
            where {$filter}
            order by product._Document503_IDRRef, product._LineNo9684";
    }

    private function additionalWorksQuery(string $filter): string
    {
        return "select
                doc._IDRRef as document_ref,
                nomenclature._Description as nomenclature_name,
                nomenclature._Fld4080 as sku,
                nomenclature._Fld39046 as sewing_cost,
                nomenclature._Fld4097 as is_service,
                characteristic._Description as characteristic_name,
                work._Fld39102 as quantity,
                work._Fld39103RRef as specification_ref,
                specification._Description as specification_name,
                cast(specification._Fld39074 as nvarchar(max)) as specification_stitches
            from _Document503_VT39099 as work
            join _Document503 as doc on doc._IDRRef = work._Document503_IDRRef
            left join _Reference242 as nomenclature on nomenclature._IDRRef = work._Fld39101RRef
            left join _Reference407 as characteristic on characteristic._IDRRef = work._Fld44389RRef
            left join _Reference342 as specification on specification._IDRRef = work._Fld39103RRef
            where {$filter}
            order by work._Document503_IDRRef, work._LineNo39100";
    }
}
