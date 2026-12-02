<?php

namespace App\Console\Commands;

use App\Support\Exceptions\OneCComException;
use App\Support\Import\OrderKeys;
use App\Support\OneC\Com\OneCComConnector;
use com_exception;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('onec:com-check
    {orders* : Заказы в виде «номер/год», например И0000000348/2026}')]
#[Description('Проверяет COM-канал к 1С: подключается и ТОЛЬКО ЧИТАЕТ названные заказы')]
class CheckOneCCom extends Command
{
    /**
     * Запрос на языке 1С, а не прямой SQL: проверяем именно тот канал, через
     * который потом пойдёт запись. Номер в 1С уникален только в пределах года.
     */
    private const QUERY = <<<'TEXT'
        ВЫБРАТЬ
            Заказ.Номер КАК Номер,
            Заказ.Дата КАК Дата,
            Заказ.Проведен КАК Проведен,
            Заказ.ПометкаУдаления КАК ПометкаУдаления,
            ЕСТЬNULL(Заказ.Подразделение.Наименование, "") КАК Подразделение
        ИЗ
            Документ.ЗаказНаПроизводство КАК Заказ
        ГДЕ
            Заказ.Номер = &Номер
            И ГОД(Заказ.Дата) = &Год
        TEXT;

    public function handle(): int
    {
        try {
            $keys = OrderKeys::parse((array) $this->argument('orders'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $started = microtime(true);

        try {
            $connection = OneCComConnector::fromConfig()->connect();
        } catch (OneCComException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Подключено к 1С за %.1f с', microtime(true) - $started));

        $notFound = 0;

        try {
            foreach ($keys as [$number, $year]) {
                $found = $this->show($connection, $number, $year);
                $notFound += $found ? 0 : 1;
            }
        } catch (com_exception $exception) {
            $this->error('Ошибка при чтении через COM: ' . $exception->getMessage());

            return self::FAILURE;
        }

        return $notFound === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function show(object $connection, string $number, int $year): bool
    {
        $query = $connection->NewObject('Запрос');
        $query->Текст = self::QUERY;
        $query->УстановитьПараметр('Номер', $number);
        $query->УстановитьПараметр('Год', $year);

        $selection = $query->Выполнить()->Выбрать();
        $found = false;

        while ($selection->Следующий()) {
            $found = true;

            $this->line(sprintf(
                '%s/%d  %s  подразделение: «%s»  проведён: %s  помечен на удаление: %s',
                $selection->Номер,
                $year,
                date('d.m.Y H:i', variant_date_to_timestamp($selection->Дата)),
                $selection->Подразделение,
                $selection->Проведен ? 'да' : 'нет',
                $selection->ПометкаУдаления ? 'да' : 'нет'
            ));
        }

        if (! $found) {
            $this->warn("не найден: {$number}/{$year}");
        }

        return $found;
    }
}
