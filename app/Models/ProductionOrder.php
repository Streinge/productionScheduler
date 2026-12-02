<?php

namespace App\Models;

use App\Enums\OrderType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * `approved_by_manager_at` — дата и время создания заказа в 1С. Имя `created_at`
 * занято самим Eloquent (момент создания нашей строки), поэтому дата из 1С
 * лежит под своим именем.
 */
class ProductionOrder extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number',
        'order_year',
        'workshop_section_id',
        'desired_ready_at',
        'planned_production_at',
        'counterparty',
        'approved_by_sales_head_at',
        'approved_by_sales_head',
        'approved_by_manager_at',
        'one_time_sewing_cost',
        'one_time_quantity',
        'parent_order_id',
        'work_amount',
        'closed_at',
        'order_type'
    ];

    /** Суффиксы номера внутренних заказов (решение пользователя 2026-09-29). */
    public const EMBROIDERY_SUFFIX = 'выш';
    public const LOGO_SUFFIX = 'лог';

    public function workshopSection(): BelongsTo
    {
        return $this->belongsTo(WorkshopSection::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProductionOrderItem::class);
    }

    public function additionalWorks(): HasMany
    {
        return $this->hasMany(ProductionOrderAdditionalWork::class);
    }

    public function manualReviews(): HasMany
    {
        return $this->hasMany(ProductionOrderManualReview::class);
    }

    /**
     * Внутренний заказ вышивки или логотипов создан нами из доп. работ
     * пошивного заказа: в 1С его нет, записывать в 1С нечего.
     */
    public function parentOrder(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_order_id');
    }

    public function internalOrders(): HasMany
    {
        return $this->hasMany(self::class, 'parent_order_id');
    }

    public function isInternal(): bool
    {
        return $this->parent_order_id !== null;
    }

    /** Факты: когда и где заказ фактически шился (пишутся при закрытии). */
    public function archives(): HasMany
    {
        return $this->hasMany(ProductionOrderArchive::class);
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * Заказы в работе: утверждённые НОП, не убранные из работы и не закрытые. Закрытый заказ —
     * факт, а не план: в план он больше не возвращается.
     */
    public function scopeInWork(Builder $query): Builder
    {
        return $query->whereNull('archived_at')->whereNull('closed_at')->where('approved_by_sales_head', true);
    }

    /**
     * Заказы, без разбора которых план не собрать: с причиной разбора или без
     * единой позиции — то же условие, на котором отказывает сборка плана.
     */
    public function scopeBlockingPlan(Builder $query): Builder
    {
        return $query->inWork()->where(fn (Builder $inner) => $inner
            ->has('manualReviews')
            ->orWhereDoesntHave('items'));
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by_id');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Убрать заказ из работы: в план он не попадает и из 1С не обновляется.
     *
     * Кто и когда убрал, хранится рядом с пометкой: на боевом сервере это
     * разовая операция над сотнями старых заказов, и одного флага мало.
     * Повторное архивирование не перетирает первого — иначе следа о том, кто
     * принял решение, не остаётся.
     */
    public function archive(User $admin): void
    {
        if ($this->isArchived()) {
            return;
        }

        DB::transaction(function () use ($admin) {
            $this->archived_at = now();
            $this->archived_by_id = $admin->id;
            $this->save();

            $this->internalOrders->each(fn (ProductionOrder $internal) => $internal->archive($admin));
        });
    }

    /** Вернуть заказ в работу: при следующем импорте он снова обновится. */
    public function returnFromArchive(): void
    {
        if (! $this->isArchived()) {
            return;
        }

        DB::transaction(function () {
            $this->archived_at = null;
            $this->archived_by_id = null;
            $this->save();

            $this->internalOrders->each(fn (ProductionOrder $internal) => $internal->returnFromArchive());
        });
    }

    protected function casts(): array
    {
        return [
            'desired_ready_at' => 'date:Y-m-d',
            'planned_production_at' => 'date:Y-m-d',
            'approved_by_sales_head_at' => 'date:Y-m-d',
            'approved_by_sales_head' => 'boolean',
            'approved_by_manager_at' => 'datetime:c',
            'archived_at' => 'datetime',
            'closed_at' => 'datetime',
            'onec_changed_at' => 'datetime',
            'order_type' => OrderType::class,
            'order_year' => 'integer',
            'one_time_sewing_cost' => 'float',
            'one_time_quantity' => 'integer',
            'work_amount' => 'float',
            'manual_start_at' => 'immutable_datetime',
            'manual_end_at' => 'immutable_datetime',
            'manual_ready_at' => 'immutable_datetime',
            'manual_schedule_version' => 'integer'
        ];
    }
}
