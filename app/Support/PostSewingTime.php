<?php

namespace App\Support;

use App\Casts\AsPostSewingTime;
use App\Enums\PostSewingOperation;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\Castable;
use InvalidArgumentException;
use JsonSerializable;

/**
 * Дополнительные затраты времени после отшива (в минутах).
 */
final readonly class PostSewingTime implements Castable, JsonSerializable
{
    /** @param array<string, int> $minutes ключ — PostSewingOperation::value */
    private function __construct(private array $minutes) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /** @param array<string, int> $data например ['pressing' => 60, 'packaging' => 30] */
    public static function fromArray(array $data): self
    {
        $minutes = [];

        foreach ($data as $key => $value) {
            $operation = PostSewingOperation::from($key); // неизвестный ключ → исключение
            $minutes[$operation->value] = self::validate($value);
        }

        return new self($minutes);
    }

    /** Возвращает новый объект с изменённой составляющей. */
    public function with(PostSewingOperation $operation, int $minutes): self
    {
        return new self([...$this->minutes, $operation->value => self::validate($minutes)]);
    }

    public function get(PostSewingOperation $operation): int
    {
        return $this->minutes[$operation->value] ?? 0;
    }

    /** Суммарное время всех операций. */
    public function total(): int
    {
        return array_sum($this->minutes);
    }


    /** Все операции по порядку enum, отсутствующие = 0. */
    public function toArray(): array
    {
        $result = [];

        foreach (PostSewingOperation::cases() as $operation) {
            $result[$operation->value] = $this->get($operation);
        }

        return $result;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public static function castUsing(array $arguments): string
    {
        return AsPostSewingTime::class;
    }

    private static function validate(mixed $value): int
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException('Время операции должно быть целым числом минут >= 0');
        }

        return $value;
    }
}
