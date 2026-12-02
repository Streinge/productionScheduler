<?php

namespace App\Support\Planning;

use App\Enums\OrderType;
use App\Models\ProductionOrder;
use App\Support\DepartmentMap;

/**
 * Куда можно переносить заказ — по его типу (решения пользователя
 * 2026-09-29): вышивку — только в очереди вышивки, логотипы — только в очереди
 * логотипов; пошивочный заказ (и из «Распределения») на вышивку и логотипы —
 * нельзя.
 */
final class MoveRules
{
    public const SEWING_TO_EMBROIDERY = 'Пошивочный заказ нельзя перенести на вышивку или логотипы';
    public const EMBROIDERY_TO_SEWING = 'Заказ вышивки или логотипа нельзя перенести на пошивочный участок';
    public const EMBROIDERY_ONLY = 'Заказ вышивки можно двигать только в очереди вышивки';
    public const LOGO_ONLY = 'Заказ логотипа можно двигать только в очереди логотипов';
    public const CLOSED_SECTION = 'Участок закрыт: производительность пошива равна нулю. Выберите другой участок';

    public function __construct(private readonly DepartmentMap $departments) {}

    /** Почему перенос нельзя; null — можно. */
    public function refusal(ProductionOrder $order, int $targetSectionId): ?string
    {
        if (in_array($targetSectionId, app(SectionProductivity::class)->closedExtraIds(), true)) {
            return self::CLOSED_SECTION;
        }
        $embroidery = $this->departments->sectionOf(DepartmentMap::EMBROIDERY_TARGET)->id;
        $logo = $this->departments->sectionOf(DepartmentMap::LOGO_TARGET)->id;

        return match ($order->order_type) {
            OrderType::Embroidery => match ($targetSectionId) {
                $embroidery => null,
                $logo => self::EMBROIDERY_ONLY,
                default => self::EMBROIDERY_TO_SEWING
            },
            OrderType::Logo => match ($targetSectionId) {
                $logo => null,
                $embroidery => self::LOGO_ONLY,
                default => self::EMBROIDERY_TO_SEWING
            },
            default => in_array($targetSectionId, [$embroidery, $logo], true)
                ? self::SEWING_TO_EMBROIDERY
                : null
        };
    }
}
