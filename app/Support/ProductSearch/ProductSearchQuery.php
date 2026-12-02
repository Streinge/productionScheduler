<?php

namespace App\Support\ProductSearch;

final class ProductSearchQuery
{
    public const COMMON_WORDS = [
        'костюм', 'рабочий', 'зимний', 'женский', 'летний', 'фартук', 'халат',
        'мужской', 'утепленный', 'соп'
    ];

    public const COLORS = [
        'синий', 'темно-синий', 'т.-синий', 'василек', 'василёк', 'серый',
        'т.-серый', 'темно-серый', 'светло-серый', 'голубой', 'белый', 'изумруд',
        'красный', 'желтый', 'черный', 'чёрный', 'зеленый', 'бежевый'
    ];

    private const SIZE = '~^(?:р\.)?(?:[0-9]{2,3}(?:-[0-9]{2,3})?(?:/[0-9]{2,3}(?:-[0-9]{2,3})?)?|[0-9]?x*[sml](?:\([0-9/-]*\))?)$~u';

    /**
     * @param  string[]  $words
     */
    private function __construct(
        public readonly string $phrase,
        public readonly array $words
    ) {}

    public static function of(string $input): self
    {
        $phrase = trim(preg_replace('/\s+/u', ' ', $input));

        $words = [];

        // Со списком «отдельно не ищем» сверяются основы от трёх букв:
        // у коротких цветов длиннее не бывает («синий», «синего» — «син»).
        $skipped = array_map(
            fn (string $word) => self::stem($word, self::MIN_SKIPPED_STEM),
            array_merge(self::COMMON_WORDS, self::COLORS)
        );

        foreach (preg_split('/[\s,]+/u', mb_strtolower($phrase), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (preg_match(self::SIZE, $word) === 1
                || in_array(self::stem($word, self::MIN_SKIPPED_STEM), $skipped, true)
            ) {
                continue;
            }

            $words[] = self::stem($word);
        }

        return new self($phrase, array_values(array_unique($words)));
    }

    /**
     * Окончания, которые отрезаются у слова, — сначала длинные.
     */
    private const ENDINGS = [
        'ого', 'его', 'ому', 'ему', 'ыми', 'ими', 'ами', 'ями',
        'ий', 'ый', 'ой', 'ей', 'ая', 'яя', 'ое', 'ее', 'ие', 'ые', 'ую', 'юю',
        'их', 'ых', 'ом', 'ем', 'ам', 'ям', 'ах', 'ях', 'ов', 'ев',
        'а', 'я', 'ы', 'и', 'у', 'ю', 'о', 'е', 'ь'
    ];

    /** Основа короче не остаётся: «дока» не превращается в «док» (найдётся «Доктор»). */
    private const MIN_STEM = 4;

    private const MIN_SKIPPED_STEM = 3;

    /**
     * Основа слова: без окончания, чтобы «летняя» нашла «летний», а
     * «женская» совпала со словом «женский» из списка «отдельно не ищем».
     * Ищется она потом вхождением подстроки (решение пользователя 2026-09-25).
     *
     * Режется только чисто русское слово: артикул («м1126б», «кур319»),
     * латиница и сокращения с точкой («т.-серый») остаются как есть.
     */
    public static function stem(string $word, int $minStem = self::MIN_STEM): string
    {
        if (preg_match('/^[а-яё-]+$/u', $word) !== 1) {
            return $word;
        }

        foreach (self::ENDINGS as $ending) {
            $stemLength = mb_strlen($word) - mb_strlen($ending);

            if ($stemLength >= $minStem && mb_substr($word, $stemLength) === $ending) {
                return mb_substr($word, 0, $stemLength);
            }
        }

        return $word;
    }

    public function isEmpty(): bool
    {
        return $this->phrase === '';
    }
}
