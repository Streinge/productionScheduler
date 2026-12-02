<?php

namespace App\Support\SewingCosts;

/**
 * Артикул заказа в ячейке файла цен — целым словом (решение пользователя
 * 2026-10-02).
 *
 * В ячейке бывает не один артикул: «БР086/МОД951», «КОС866 (КУР274/ БР008)»,
 * «М1155 ТОЛ001 ТОЛ002». Регистр не важен, латинские буквы, похожие на
 * русские, считаются русскими (`M1144` = `М1144`), пробел между буквами и
 * цифрами артикула не важен (`МОД 951` = `МОД951`). Целое слово: соседи —
 * не буквы, не цифры и не «_»; `КУР261` не находится в `КУР261/1` —
 * номер через дробь у заказчика означает другой артикул (`БР034/1`).
 */
final class SkuMatch
{
    private const LOOKALIKES = [
        'A' => 'А', 'B' => 'В', 'C' => 'С', 'E' => 'Е', 'H' => 'Н', 'K' => 'К',
        'M' => 'М', 'O' => 'О', 'P' => 'Р', 'T' => 'Т', 'X' => 'Х', 'Y' => 'У'
    ];

    public static function matches(string $sku, ?string $cell): bool
    {
        $needle = preg_replace('/\s+/u', '', self::normalize($sku));

        if ($cell === null || $needle === '') {
            return false;
        }

        $haystack = preg_replace('/(\p{L})\s+(\d)/u', '$1$2', self::normalize($cell));
        $pattern = '/(?<![\p{L}\d_])' . preg_quote($needle, '/') . '(?![\p{L}\d_])(?!\/\d)/u';

        return preg_match($pattern, $haystack) === 1;
    }

    private static function normalize(string $text): string
    {
        return strtr(mb_strtoupper(trim($text)), self::LOOKALIKES);
    }
}
