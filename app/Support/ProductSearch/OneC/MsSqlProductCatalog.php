<?php

namespace App\Support\ProductSearch\OneC;

use App\Support\Import\OneC\MsSqlOrderSource;
use App\Support\Import\OneC\OneCValue;
use App\Support\ProductSearch\OneCProduct;
use App\Support\ProductSearch\OneCProductCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MsSqlProductCatalog implements OneCProductCatalog
{
    /**
     * Элемент справочника (не группа), не помечен на удаление, не услуга.
     * Этим отбором сверяется цена уже известного нам изделия.
     */
    private const FILTER = 'nomenclature._Folder = 0x01
              and nomenclature._Marked = 0x00
              and nomenclature._Fld4097 = 0x00';

    /**
     * Все группы внутри «Готовой продукции», на любой глубине.
     *
     * У элемента в 1С записан только ближайший родитель, а глубина дерева
     * разная: «Готовая продукция → Трикотаж» и «Готовая продукция → Летняя
     * рабочая одежда → Костюмы». Поэтому группы собираются рекурсивно: сперва
     * сама папка в корне справочника, затем её дочерние группы, затем их
     * дочерние — пока находятся. Нулевой GUID родителя — корень.
     */
    private const FINISHED_FOLDERS = "with finished_folders as (
                select folder._IDRRef as ref
                from _Reference242 as folder
                where folder._Folder = 0x00
                  and folder._ParentIDRRef = 0x00000000000000000000000000000000
                  and folder._Description = N'Готовая продукция'
                union all
                select child._IDRRef
                from _Reference242 as child
                join finished_folders on child._ParentIDRRef = finished_folders.ref
                where child._Folder = 0x00
            ) ";

    /**
     * Что предлагается менеджеру (решения пользователя 2026-09-25): только
     * вид «Продукция», только внутри «Готовой продукции» и только с артикулом.
     * Материалы, товары для перепродажи и шевроны на рабочие участки не
     * ставятся, а изделие без артикула выбрать всё равно нельзя.
     */
    private const SEARCH_FILTER = self::FILTER . "
              and nomenclature._ParentIDRRef in (select ref from finished_folders)
              and rtrim(nomenclature._Fld4080) <> ''
              and nomenclature._Fld4081RRef in (
                  select kind._IDRRef from _Reference95 as kind where kind._Description = N'Продукция'
              )";

    private const COLUMNS = 'nomenclature._IDRRef as ref,
                nomenclature._Description as name,
                nomenclature._Fld4080 as sku,
                nomenclature._Fld39046 as sewing_cost';

    public function byPhrase(string $phrase, int $limit): Collection
    {
        return $this->select([$phrase], $limit);
    }

    public function byAllWords(array $words, int $limit): Collection
    {
        if ($words === []) {
            return new Collection();
        }

        return $this->select($words, $limit);
    }

    public function byRef(string $ref): ?OneCProduct
    {
        if (preg_match('/^[0-9a-f]{32}$/', $ref) !== 1) {
            return null;
        }

        // Тот же отбор, что у поиска: по ссылке заводится только то, что поиск
        // мог предложить, а не любой элемент справочника с подставленным GUID.
        $rows = DB::connection(MsSqlOrderSource::CONNECTION)->select(
            self::FINISHED_FOLDERS . 'select ' . self::COLUMNS . '
            from _Reference242 as nomenclature
            where ' . self::SEARCH_FILTER . "
              and nomenclature._IDRRef = 0x{$ref}"
        );

        return $rows === [] ? null : self::product($rows[0]);
    }

    /**
     * Наше название уже прошло через `OneCValue::text()`: пробельные серии
     * схлопнуты. В 1С у 695 названий двойной пробел (проверено на копии базы
     * 2026-09-25), серий длиннее нет, табуляция одна. Поэтому название из 1С
     * приводится к тому же виду прямо в запросе — иначе такие изделия не
     * находятся, и цену из 1С спрашивали бы у менеджера.
     */
    public function byNameAndSku(string $name, string $sku): ?OneCProduct
    {
        $rows = DB::connection(MsSqlOrderSource::CONNECTION)->select(
            'select top 1 ' . self::COLUMNS . '
            from _Reference242 as nomenclature
            where ' . self::FILTER . "
              and rtrim(replace(replace(replace(nomenclature._Description, char(9), N' '), N'  ', N' '), N'  ', N' ')) = ?" . '
              and rtrim(nomenclature._Fld4080) = ?
            order by nomenclature._Fld39046 desc',
            [$name, $sku]
        );

        return $rows === [] ? null : self::product($rows[0]);
    }

    /**
     * «ё» и «е» сравниваются как одна буква.
     *
     * Сортировка базы `Cyrillic_General_CI_AS` к регистру безразлична, а к
     * диакритике — нет: «черный» не находит «чёрный» (на копии базы 173 против
     * 3). Поэтому «ё» убирается с обеих сторон: в названии — прямо в запросе
     * (`replace` сравнивает по сортировке колонки, то есть заодно ловит «Ё»), в
     * словах запроса — здесь.
     *
     * Одна строка на артикул (решение пользователя 2026-09-25). В 1С каждый
     * размер — отдельный элемент, и без группировки `top 20` целиком съедают
     * размеры одной модели: «халат медицинский» — 106 элементов на 5 артикулов.
     * `row_number()` нумерует элементы внутри каждого артикула, остаётся первый:
     * самый дешёвый среди размеров с ценой — дороже бывают только нестандартные
     * размеры с надбавками. Ноль в цене означает «цены нет», такие элементы
     * идут последними; если цены нет ни у кого, остаётся первый по названию.
     *
     * @param  string[]  $fragments
     * @return Collection<int, OneCProduct>
     */
    private function select(array $fragments, int $limit): Collection
    {
        // Каждый кусок ищется и в названии, и в артикуле: менеджер, который
        // помнит «КУР319», вводит артикул, а не название.
        $conditions = array_fill(
            0,
            count($fragments),
            "(replace(nomenclature._Description, N'ё', N'е') like ? escape '\\'
                    or rtrim(nomenclature._Fld4080) like ? escape '\\')"
        );

        $bindings = [];

        foreach ($fragments as $fragment) {
            $pattern = '%' . self::escapeLike(self::withoutYo($fragment)) . '%';
            $bindings[] = $pattern;
            $bindings[] = $pattern;
        }

        $rows = DB::connection(MsSqlOrderSource::CONNECTION)->select(
            self::FINISHED_FOLDERS . ', matched as (
                select ' . self::COLUMNS . ',
                    row_number() over (
                        partition by rtrim(nomenclature._Fld4080)
                        order by
                            case when nomenclature._Fld39046 > 0 then 0 else 1 end,
                            nomenclature._Fld39046,
                            nomenclature._Description
                    ) as place_in_sku
                from _Reference242 as nomenclature
                where ' . self::SEARCH_FILTER . '
                  and ' . implode(' and ', $conditions) . '
            )
            select top ' . (int) $limit . ' ref, name, sku, sewing_cost
            from matched
            where place_in_sku = 1
            order by name',
            $bindings
        );

        return (new Collection($rows))->map(fn (object $row) => self::product($row));
    }

    public static function product(object $row): OneCProduct
    {
        $sku = OneCValue::text($row->sku);
        $cost = OneCValue::amount($row->sewing_cost);

        return new OneCProduct(
            ref: (string) OneCValue::guid($row->ref),
            name: OneCValue::text($row->name),
            sku: $sku === '' ? null : $sku,
            sewingCost: $cost === 0.0 ? null : $cost
        );
    }

    public static function withoutYo(string $value): string
    {
        return str_replace(['ё', 'Ё'], ['е', 'Е'], $value);
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_', '['], ['\\\\', '\\%', '\\_', '\\['], $value);
    }
}
