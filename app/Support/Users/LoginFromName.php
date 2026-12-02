<?php

namespace App\Support\Users;

/**
 * Логин из имени ответственного в 1С (решения пользователя 2026-09-27).
 *
 * «Лазурина Т.В.» → `lazurina`: фамилия латиницей, маленькими буквами, по
 * правилам загранпаспорта. Фамилия занята — `lazurina.tv`, занято и это —
 * `lazurina.tv2`, `lazurina.tv3`…
 */
final class LoginFromName
{
    /** Транслитерация загранпаспорта (приказ МВД № 889, ICAO). */
    private const LETTERS = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
        'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm',
        'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
        'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
        'ъ' => 'ie', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'iu', 'я' => 'ia',
    ];

    /**
     * Первый свободный логин по порядку.
     *
     * @param  callable(string): bool  $isTaken
     */
    public function pick(string $name, callable $isTaken): string
    {
        foreach ($this->candidates($name) as $login) {
            if (! $isTaken($login)) {
                return $login;
            }
        }

        // Кандидаты кончаются только вместе с цифрами — сюда не дойти.
        throw new \LogicException("Не удалось подобрать логин для «{$name}»");
    }

    /**
     * @return \Generator<int, string>
     */
    public function candidates(string $name): \Generator
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);
        $surname = $this->latin(array_shift($words) ?? '');
        $initials = $this->latin($this->initials($words));

        yield $surname;

        $base = $initials === '' ? $surname : "{$surname}.{$initials}";

        if ($initials !== '') {
            yield $base;
        }

        for ($number = 2; ; $number++) {
            yield $base . $number;
        }
    }

    /**
     * «Т.В.» и «Е. А.» — первые буквы имени и отчества.
     *
     * @param  string[]  $words
     */
    private function initials(array $words): string
    {
        $letters = '';

        foreach ($words as $word) {
            foreach (explode('.', $word) as $part) {
                if ($part !== '') {
                    $letters .= mb_substr($part, 0, 1);
                }
            }
        }

        return $letters;
    }

    /**
     * Латиница маленькими буквами. Дефис двойной фамилии сохраняется, прочие
     * знаки выбрасываются.
     */
    private function latin(string $text): string
    {
        $result = '';

        foreach (mb_str_split(mb_strtolower($text)) as $char) {
            if (isset(self::LETTERS[$char])) {
                $result .= self::LETTERS[$char];
            } elseif (preg_match('/[a-z0-9-]/', $char) === 1) {
                $result .= $char;
            }
        }

        return $result;
    }
}
