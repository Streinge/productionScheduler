<?php

namespace App\Enums;

enum ManualReviewReason: string
{
    case EmptyTableParts = 'emptyTableParts';
    case NoProducts = 'noProducts';
    case SampleWithoutProducts = 'sampleWithoutProducts';
    case MissingSku = 'missingSku';
    case AdditionalWorkMissingSku = 'additionalWorkMissingSku';
    case ServiceWithoutSku = 'serviceWithoutSku';
    case MissingPrice = 'missingPrice';
    case FractionalQuantity = 'fractionalQuantity';
    // Больше не ставится: заказ из плана, изменённый в 1С, помечается на
    // самом заказе (`onec_changed_at`, этап 4, 2026-09-30). Оставлено ради
    // строк, записанных раньше: их подпись нужна экрану разбора.
    case ChangedWhileStarted = 'changedWhileStarted';
    case MixedProducts = 'mixedProducts';
    case LogoWorkUnclear = 'logoWorkUnclear';
    case SewingWithExtraWorks = 'sewingWithExtraWorks';
    case ExtraWorkUnclear = 'extraWorkUnclear';
    // Больше не ставится: давно не шитый артикул берёт цену из файла цен
    // (решение пользователя 2026-10-02). Оставлено ради строк, записанных раньше.
    case OutdatedSewingCost = 'outdatedSewingCost';
    case FileSewingCostUnresolved = 'fileSewingCostUnresolved';
    case EmbroideryInSewingDepartment = 'embroideryInSewingDepartment';

    /**
     * Причины, которые закрывает разовая стоимость пошива заказа, введённая
     * НПР на экране разбора (решение пользователя 2026-09-29).
     */
    public function isClosedByOneTimeCost(): bool
    {
        return in_array($this, [self::ServiceWithoutSku, self::MissingPrice, self::SewingWithExtraWorks, self::SampleWithoutProducts], true);
    }

    public function label(): string
    {
        return match($this) {
            self::EmptyTableParts => 'В заказе нет ни продукции, ни дополнительных работ',
            self::NoProducts => 'В заказе только дополнительные работы, продукции нет',
            self::SampleWithoutProducts => 'Образец: задайте количество и стоимость пошива за единицу',
            self::MissingSku => 'У продукции нет артикула',
            self::AdditionalWorkMissingSku => 'У дополнительной работы нет артикула',
            self::ServiceWithoutSku => 'Услуга без артикула и цены: задайте стоимость пошива',
            self::MissingPrice => 'Не найдена стоимость пошива',
            self::FractionalQuantity => 'Дробное количество: заказ нужно исправить в 1С',
            self::ChangedWhileStarted => 'Заказ изменился в 1С, но его уже начали шить',
            self::MixedProducts => 'Разные изделия (артикулы) в одном заказе: его нужно разделить в 1С',
            self::LogoWorkUnclear => 'Вышивка или логотип не распознаны: трудозатраты не посчитать',
            self::SewingWithExtraWorks => 'В пошивном заказе услуги по пошиву',
            self::ExtraWorkUnclear => 'Доп. работа пошивного заказа не распознана: трудозатраты не посчитать',
            self::OutdatedSewingCost => 'Проверьте стоимость пошива: артикул давно не шили',
            self::FileSewingCostUnresolved => 'Цены пошива нет в файле цен или вариантов несколько: задайте её',
            self::EmbroideryInSewingDepartment => 'Заказ вышивки в пошивном подразделении: смените подразделение в 1С на «Логотипы, печать, вышивка»',
        };
    }
}
