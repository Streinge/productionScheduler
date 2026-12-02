<?php

namespace App\Support\OneC\Com;

use App\Support\Exceptions\OneCComException;
use com_exception;

/**
 * Поднимает COM-соединение с информационной базой 1С.
 *
 * Соединение дорогое — секунда и больше, плюс клиентская лицензия 1С на всё
 * время жизни. Поэтому пакет записей делается одной сессией: соединение
 * берётся один раз и передаётся дальше, а не поднимается на каждый заказ.
 */
final class OneCComConnector
{
    /**
     * @param  array{server: ?string, base: ?string, user: ?string, password: ?string}  $config
     */
    public function __construct(private readonly array $config) {}

    public static function fromConfig(): self
    {
        return new self(config('onec.com'));
    }

    /**
     * @return object  объект соединения 1С (COM), через него доступен глобальный контекст
     *
     * @throws OneCComException
     */
    public function connect(): object
    {
        foreach (['server', 'base', 'user'] as $key) {
            if (blank($this->config[$key] ?? null)) {
                throw new OneCComException(
                    'Не задано подключение к 1С: заполните ONEC_COM_SERVER, ONEC_COM_BASE и ONEC_COM_USER в .env.'
                );
            }
        }

        if (! class_exists(\COM::class)) {
            throw new OneCComException(
                'В PHP не включено расширение com_dotnet: добавьте extension=com_dotnet в php.ini.'
            );
        }

        try {
            \app(\App\Support\OperationLog::class)->event('onec.com.connecting', [
                'server' => $this->config['server'],
                'base' => $this->config['base'],
            ], channel: 'onec');
            // CP_UTF8: имена методов и реквизитов 1С — кириллица, а исходники
            // PHP в UTF-8. Без этого COM получит имена в кодировке по
            // умолчанию и не найдёт ни «Документы», ни «Подразделение».
            $connector = new \COM('V83.COMConnector', null, CP_UTF8);

            return $connector->Connect($this->connectionString());
        } catch (com_exception $e) {
            throw new OneCComException('Не удалось подключиться к 1С через COM: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Строка вида `Srvr="localhost";Ref="UPP";Usr="…";Pwd="…"`.
     *
     * Значения в 1С заключаются в двойные кавычки, а кавычка внутри значения
     * удваивается — так пароль с кавычкой не обрывает строку.
     */
    public function connectionString(): string
    {
        $parts = [
            'Srvr' => $this->config['server'],
            'Ref' => $this->config['base'],
            'Usr' => $this->config['user'],
            'Pwd' => (string) ($this->config['password'] ?? ''),
        ];

        $pairs = [];

        foreach ($parts as $name => $value) {
            $pairs[] = $name . '="' . str_replace('"', '""', (string) $value) . '"';
        }

        return implode(';', $pairs);
    }
}
