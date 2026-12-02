<?php

namespace Tests\Support;

use App\Support\Import\SewingHistory;
use Carbon\CarbonImmutable;

/**
 * Подменная история 1С: по умолчанию артикул не шили ни разу — значит цена из
 * 1С верная, и импорт не шлёт заказы на проверку стоимости.
 */
class FakeSewingHistory implements SewingHistory
{
    /** @var array<string, string>  артикул → дата последнего исполненного заказа */
    public array $lastExecuted = [];

    /** @var array<string, float>  артикул → самая маленькая цена размеров в 1С */
    public array $minCosts = [];

    /** @var string[]  о каких артикулах спрашивали */
    public array $asked = [];

    public function lastExecutedAt(string $sku, string $exceptNumber, int $exceptYear): ?CarbonImmutable
    {
        $this->asked[] = $sku;

        return isset($this->lastExecuted[$sku]) ? CarbonImmutable::parse($this->lastExecuted[$sku]) : null;
    }

    public function minSewingCost(string $sku): ?float
    {
        return $this->minCosts[$sku] ?? null;
    }
}
