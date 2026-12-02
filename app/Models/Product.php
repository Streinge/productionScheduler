<?php

namespace App\Models;

use App\Enums\SewingCostSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Product extends Model
{
    use HasFactory;
    
    protected $fillable = ["nomenclature_id", "product_characteristic_name"];

    public function nomenclature()
    {
        return $this->belongsTo(Nomenclature::class);
    }

    public function specificationItems()
    {
        return $this->hasMany(SpecificationItem::class);
    }

    public function sewingCosts()
    {
        return $this->hasMany(ProductSewingCost::class);
    }

    public function actualSewingCost()
    {
        return $this->hasOne(ProductSewingCost::class)->where('is_actual', true);
    }

    /**
     * Последняя цена, пришедшая из 1С, — действующая она или нет.
     *
     * Условие передаётся внутрь `ofMany`: поставленное перед `latestOfMany()`
     * оно отсеивает уже выбранную «последнюю» строку, и при цене НПР сверху
     * отношение возвращало бы пустоту.
     */
    public function latestOneCSewingCost()
    {
        return $this->hasOne(ProductSewingCost::class)->ofMany(
            ['id' => 'max'],
            fn ($query) => $query->where('source', SewingCostSource::OneC)
        );
    }

    /**
     * Цена из 1С (решения пользователя 2026-09-30 и 2026-10-02): против цены,
     * которую ввёл начальник производства или взятой из файла цен, остаётся
     * большая. Проигравшая цена 1С всё равно ложится в историю —
     * недействующей: по ней видно, что пришло из 1С, и сравнение «изменился
     * ли заказ» не спотыкается о чужую цену.
     *
     * @return float действующая цена после записи
     */
    public function recordOneCSewingCost(float $cost): float
    {
        $actual = $this->actualSewingCost()->first();
        $kept = in_array($actual?->source, [SewingCostSource::HeadProduction, SewingCostSource::File], true);

        if (! $kept || $actual->sewing_cost < $cost) {
            $this->recordSewingCost($cost, SewingCostSource::OneC);

            return $cost;
        }

        if ($this->latestOneCSewingCost()->first()?->sewing_cost !== $cost) {
            $this->sewingCosts()->create([
                'sewing_cost' => $cost,
                'effective_at' => now()->format('Y-m-d'),
                'source' => SewingCostSource::OneC
            ]);
        }

        return $actual->sewing_cost;
    }

    /**
     * Цена из файла цен. Сырая цена 1С, если она была, ложится в историю
     * недействующей. Цена НПР не меньше — остаётся она.
     */
    public function recordFileSewingCost(float $cost, ?float $oneCCost): void
    {
        if ($oneCCost !== null && $this->latestOneCSewingCost()->first()?->sewing_cost !== $oneCCost) {
            $this->sewingCosts()->create([
                'sewing_cost' => $oneCCost,
                'effective_at' => now()->format('Y-m-d'),
                'source' => SewingCostSource::OneC
            ]);
        }

        $actual = $this->actualSewingCost()->first();

        if ($actual?->source === SewingCostSource::HeadProduction && $actual->sewing_cost >= $cost) {
            return;
        }

        $this->recordSewingCost($cost, SewingCostSource::File);
    }

    public function amzSewingCosts()
    {
        return $this->hasMany(ProductAmzSewingCost::class);
    }

    /** Цена потока спецодежды АМЗ; нет — на потоке берётся общая. */
    public function actualAmzSewingCost()
    {
        return $this->hasOne(ProductAmzSewingCost::class)->where('is_actual', true);
    }

    public function recordAmzSewingCost(float $cost, SewingCostSource $source, ?int $enteredById = null): void
    {
        $actual = $this->actualAmzSewingCost()->first();

        if ($actual !== null && $actual->sewing_cost === $cost) {
            return;
        }

        if ($actual !== null) {
            $actual->is_actual = false;
            $actual->save();
        }

        $stored = $this->amzSewingCosts()->create([
            'sewing_cost' => $cost,
            'effective_at' => now()->format('Y-m-d'),
            'source' => $source
        ]);

        $stored->entered_by_id = $enteredById;
        $stored->is_actual = true;
        $stored->save();
    }

    public function recordSewingCost(float $cost, SewingCostSource $source, ?int $enteredById = null): void
    {
        $actual = $this->actualSewingCost()->first();

        if ($actual !== null && (float) $actual->sewing_cost === $cost) {
            return;
        }

        if ($actual !== null) {
            $actual->is_actual = false;
            $actual->save();
        }

        $stored = $this->sewingCosts()->create([
            'sewing_cost' => $cost,
            'effective_at' => now()->format('Y-m-d'),
            'source' => $source
        ]);

        $stored->entered_by_id = $enteredById;
        $stored->is_actual = true;
        $stored->save();
    }

}
