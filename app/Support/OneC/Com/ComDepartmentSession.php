<?php

namespace App\Support\OneC\Com;

use App\Support\Exceptions\OneCComException;
use App\Support\Exceptions\OneCWriteRejectedException;
use App\Support\OneC\OneCDepartmentSession;
use App\Support\OperationLog;
use com_exception;

/**
 * Сессия записи в 1С через COM: ставит «Подразделение» заказа и перепроводит
 * его средствами платформы.
 *
 * Одна сессия — один проход писателя: соединение поднимается при первой
 * записи и живёт до конца прохода. Сессия создаётся заново на каждый проход
 * (привязка в контейнере — `bind`, не `singleton`), иначе соединение и
 * лицензия 1С висели бы, пока жив процесс.
 *
 * Не поднявшееся соединение запоминается: следующий заказ того же прохода
 * получает ту же ошибку сразу, а не ждёт ещё ~7 с неудачного подключения.
 */
final class ComDepartmentSession implements OneCDepartmentSession
{
    /**
     * Отбор тот же, что у SQL-чтения `MsSqlOrderSource::ordersByKeys`:
     * проведённые и не помеченные на удаление. Номер в 1С уникален только в
     * пределах года.
     */
    private const ORDER_QUERY = <<<'TEXT'
        ВЫБРАТЬ
            Заказ.Ссылка КАК Ссылка
        ИЗ
            Документ.ЗаказНаПроизводство КАК Заказ
        ГДЕ
            Заказ.Номер = &Номер
            И ГОД(Заказ.Дата) = &Год
            И Заказ.Проведен
            И НЕ Заказ.ПометкаУдаления
        TEXT;

    /**
     * Запрос, а не `НайтиПоНаименованию`: штатный метод берёт первый
     * попавшийся элемент и не смотрит на пометку удаления (решение
     * пользователя 2026-09-27 — ровно один живой элемент).
     */
    private const DEPARTMENT_QUERY = <<<'TEXT'
        ВЫБРАТЬ
            Подразделение.Ссылка КАК Ссылка
        ИЗ
            Справочник.Подразделения КАК Подразделение
        ГДЕ
            Подразделение.Наименование = &Наименование
            И НЕ Подразделение.ПометкаУдаления
        TEXT;

    private ?object $connection = null;

    private ?OneCComException $connectError = null;

    public function __construct(private readonly OneCComConnector $connector) {}

    public function setDepartment(string $orderNumber, int $orderYear, string $department): void
    {
        $log = app(OperationLog::class);
        $context = ['order_number' => $orderNumber, 'order_year' => $orderYear,
            'department_target' => $department];
        $started = microtime(true);
        $stageStarted = $started;
        $stage = 'connect';
        $connection = null;
        $timings = [];
        $completed = function () use ($log, &$context, &$stage, &$stageStarted, &$timings, $started): void {
            $now = microtime(true);
            $timings[$stage] = round(($now - $stageStarted) * 1000, 1);
            $log->event('onec.com.stage_completed', [...$context, 'stage' => $stage,
                'milliseconds' => round(($now - $stageStarted) * 1000, 1),
                'elapsed_ms' => round(($now - $started) * 1000, 1)], channel: 'onec');
            $stageStarted = $now;
        };

        try {
            $log->event('onec.com.started', $context, channel: 'onec');
            $connection = $this->connection();
            $completed();
            $log->event('onec.com.connected', $context, channel: 'onec');
            $stage = 'find_order';
            $order = $this->single(
                $this->select($connection, self::ORDER_QUERY, ['Номер' => $orderNumber, 'Год' => $orderYear]),
                "Заказ {$orderNumber}/{$orderYear} не найден в 1С через COM",
                "В 1С несколько заказов {$orderNumber}/{$orderYear} — какой из них менять, не ясно"
            );

            $completed();
            $stage = 'find_department';
            $departmentRef = $this->single(
                $this->select($connection, self::DEPARTMENT_QUERY, ['Наименование' => $department]),
                "В 1С нет подразделения «{$department}» (или оно помечено на удаление)",
                "В 1С несколько подразделений «{$department}» — какое ставить, не ясно"
            );
            $completed();

            // Сообщения прошлых заказов прохода не должны приклеиться к этому.
            $this->takeMessages($connection);

            $stage = 'read_document';
            $document = $order->ПолучитьОбъект();
            $document->Подразделение = $departmentRef;
            $completed();
            $stage = 'write';
            $log->event('onec.com.write_started', $context, channel: 'onec');
            $document->Записать($connection->РежимЗаписиДокумента->Проведение);
            $completed();
            // Подтверждаем только возврат метода. Состояние 1С отдельно не проверялось.
            $log->event('onec.com.write_returned', [...$context, 'result_verified' => false,
                'timings_ms' => $timings,
                'milliseconds' => round((microtime(true) - $started) * 1000, 1)], channel: 'onec');
        } catch (com_exception $exception) {
            // Блокировка заказа пользователем, ошибка проведения, обрыв
            // соединения. Причину отказа проведения 1С пишет не в ошибку, а в
            // сообщения пользователю («Отсутствует эскиз модели!»), — без них
            // НПР увидел бы только «не удалось провести».
            $reasons = array_filter([$this->description($exception), ...($connection === null ? [] : $this->takeMessages($connection))]);
            $log->event('onec.com.failed', [...$context, 'stage' => $stage,
                'timings_ms' => $timings,
                'stage_ms' => round((microtime(true) - $stageStarted) * 1000, 1),
                'elapsed_ms' => round((microtime(true) - $started) * 1000, 1),
                'exception' => $exception::class,
                'reasons' => array_map(fn (string $text) => mb_substr($text, 0, 2000), array_slice($reasons, 0, 10))], 'error', 'onec');

            throw new OneCComException(implode(' ', array_unique($reasons)), 0, $exception);
        } catch (\Throwable $exception) {
            $log->event('onec.com.failed', [...$context, 'stage' => $stage,
                'timings_ms' => $timings,
                'stage_ms' => round((microtime(true) - $stageStarted) * 1000, 1),
                'elapsed_ms' => round((microtime(true) - $started) * 1000, 1),
                'exception' => $exception::class,
                'reason' => mb_substr($exception->getMessage(), 0, 2000)], 'error', 'onec');
            throw $exception;
        }
    }

    /**
     * Текст ошибки 1С без служебной обёртки COM: `com_exception` приходит как
     * «Source: 1C:Enterprise 8.3…\nDescription: <текст>».
     */
    private function description(com_exception $exception): string
    {
        $message = $exception->getMessage();
        $position = mb_strpos($message, 'Description:');

        $text = $position === false ? $message : mb_substr($message, $position + mb_strlen('Description:'));

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Накопленные сообщения 1С: читаются и сразу очищаются
     * (`ПолучитьСообщенияПользователю(Истина)`).
     *
     * @return string[]
     */
    private function takeMessages(object $connection): array
    {
        try {
            $messages = $connection->ПолучитьСообщенияПользователю(true);
            $texts = [];

            for ($index = 0; $index < $messages->Количество(); $index++) {
                $texts[] = trim((string) $messages->Получить($index)->Текст);
            }

            return array_filter($texts);
        } catch (com_exception) {
            // Сообщения — подсказка к ошибке, а не сама ошибка: не прочитались —
            // остаётся текст исключения.
            return [];
        }
    }

    /**
     * @throws OneCComException
     */
    private function connection(): object
    {
        if ($this->connectError !== null) {
            throw $this->connectError;
        }

        if ($this->connection === null) {
            try {
                $this->connection = $this->connector->connect();
            } catch (OneCComException $exception) {
                $this->connectError = $exception;

                throw $exception;
            }
        }

        return $this->connection;
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<int, object>  значения колонки «Ссылка»
     */
    private function select(object $connection, string $text, array $parameters): array
    {
        $query = $connection->NewObject('Запрос');
        $query->Текст = $text;

        foreach ($parameters as $name => $value) {
            $query->УстановитьПараметр($name, $value);
        }

        $selection = $query->Выполнить()->Выбрать();
        $refs = [];

        while ($selection->Следующий()) {
            $refs[] = $selection->Ссылка;
        }

        return $refs;
    }

    /**
     * @param  array<int, object>  $refs
     *
     * @throws OneCWriteRejectedException
     */
    private function single(array $refs, string $noneMessage, string $manyMessage): object
    {
        if ($refs === []) {
            throw new OneCWriteRejectedException($noneMessage);
        }

        if (count($refs) > 1) {
            throw new OneCWriteRejectedException($manyMessage);
        }

        return $refs[0];
    }
}
