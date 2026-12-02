<?php

namespace App\Support;

use App\Models\WorkshopSection;
use App\Support\Exceptions\UnknownWorkshopSectionException;
use Illuminate\Support\Collection;

/**
 * Справочник: значение реквизита «Подразделение» из 1С → участок нашей схемы.
 *
 * В 1С участков нет вовсе, там подразделение — одна строка на весь документ,
 * поэтому раскладывать заказы по участкам обязано приложение. Класс отвечает
 * на единственный вопрос: пришло подразделение X, на какой участок ложится
 * заказ.
 *
 * Все правила и цифры разведки боевой базы — в CLAUDE.md, раздел «Откуда
 * берутся заказы и как ложатся на участки».
 */
class DepartmentMap
{
    /** Подразделение, которое разворачивается правилом, а не таблицей. */
    public const LOGO_DEPARTMENT = "Логотипы, печать, вышивка";

    /** Приёмник для всего, что не распознано: заказ ждёт решения НПР. */
    public const FALLBACK = ["Распределение", "Распределение"];

    /**
     * Прямое соответствие: значение из 1С → [цех, участок].
     *
     * Ключом обязана быть строка целиком: «Трикотаж АМЗ» и «Цех Коркино»
     * ведут на участки с одинаковым названием, но в разных цехах.
     */
    public const MAP = [
        "Цех Ленинский" => ["Цех Ленинский", "Основной цех"],
        "Цех ЧТЗ" => ["Цех ЧТЗ", "Основной цех"],
        "Цех АМЗ" => ["Цех АМЗ", "Поток пошива спецодежды"],
        "Трикотаж АМЗ" => ["Цех АМЗ", "Участок пошива трикотажных изделий"],
        "Цех Коркино" => ["Цех Коркино", "Участок пошива трикотажных изделий"]
    ];

    /** Слова, по которым работа считается вышивкой. */
    public const CHEVRON_WORD = "шеврон";
    public const EMBROIDERY_WORDS = ["вышив", self::CHEVRON_WORD];

    /** Слово доп. работы нанесения логотипа и слово продукции-этикетки. */
    public const LOGO_WORD = "лого";
    public const LOGO_WORDS = [self::LOGO_WORD, "шелкотрансфер"];
    public const LABEL_WORD = "этикетк";

    /** Слово, по которому строка считается услугой по пошиву. */
    public const SEWING_SERVICE_WORD = "услуг";

    /** Участок, на котором действует цена пошива АМЗ (решение пользователя 2026-10-02). */
    public const AMZ_FLOW_TARGET = ["Цех АМЗ", "Поток пошива спецодежды"];

    /** Куда ложится заказ подразделения «Логотипы, печать, вышивка». */
    public const EMBROIDERY_TARGET = ["Цех Ленинский", "Участок вышивки"];
    public const LOGO_TARGET = ["Цех Ленинский", "Участок нанесения логотипов"];

    public const EXTRA_SEWING = [
        "Цех Ленинский" => [
            ["Цех Ленинский", "Участок пошива легкой униформы"],
            ["Цех Ленинский", "Участок пошива парадной формы"],
            ["Цех Ленинский", "Участок пошива головных уборов"]
        ],
        "Цех Коркино" => [
            ["Цех Коркино", "Поток пошива спецодежды"]
        ]
    ];

    public static function logoEnabled(): bool
    {
        return (bool) config('plan.logo_section_enabled');
    }

    /**
     * Заказ «Логотипы, печать, вышивка», в котором нет вышивки, при
     * выключенном участке логотипов не импортируется вовсе (решение
     * пользователя 2026-10-02): этикетки, термоэтикетки, шелкотрансфер и
     * нераспознанное забываются, а не уходят на разбор.
     *
     * @param  string[]  $workNames
     */
    public function isForgotten(string $department, array $workNames): bool
    {
        return ! self::logoEnabled()
            && $department === self::LOGO_DEPARTMENT
            && ! $this->containsAny($workNames, self::EMBROIDERY_WORDS);
    }

    /**
     * Участок, на который ложится заказ.
     *
     * @param  string    $department  значение «Подразделение» из шапки заказа
     * @param  string[]  $workNames   названия номенклатуры заказа из обеих
     *                                табличных частей — «Продукция» и
     *                                «ДополнительныеРаботы»
     * @return WorkshopSection|null   null — решение принять нечем, заказ уходит
     *                                в режим «Ручная обработка заказов НПР»
     *
     * @throws UnknownWorkshopSectionException если участка нет в справочнике базы
     */
    public function resolve(string $department, array $workNames = []): ?WorkshopSection
    {
        $target = $department === self::LOGO_DEPARTMENT
            ? $this->resolveLogoDepartment($workNames)
            : (self::MAP[$department] ?? self::FALLBACK);

        if ($target === null) {
            return null;
        }

        [$workshopName, $sectionName] = $target;

        return $this->findSection($workshopName, $sectionName);
    }

    /**
     * Участки, на которые заказ может лечь автоматически.
     *
     * «Распределение» сюда не входит: это приёмник нераспознанного, а не
     * рабочий участок.
     *
     * @return Collection<int, WorkshopSection>
     */
    public function workingSections(): Collection
    {
        $targets = collect(self::MAP)
            ->values()
            ->merge(array_merge(...array_values(self::EXTRA_SEWING)))
            ->push(self::EMBROIDERY_TARGET)
            ->when(self::logoEnabled(), fn (Collection $targets) => $targets->push(self::LOGO_TARGET))
            ->unique(fn (array $target) => implode("|", $target));

        return $targets
            ->map(fn (array $target) => $this->findSection($target[0], $target[1]))
            ->sortBy(fn (WorkshopSection $section) => [
                $section->workshop->sort_order,
                $section->sort_order
            ])
            ->values();
    }

    /**
     * Доп. участок → основной участок его цеха: Медицина, Парадка, Шапки →
     * Основной цех Ленинского, Поток Коркино → Трикотаж Коркино. Нет у
     * доп. участка производительности — его заказы уходят на основной
     * (решение пользователя 2026-10-03).
     *
     * @return array<int, int>
     */
    public function extraSewingMains(): array
    {
        $mains = [];

        foreach (self::EXTRA_SEWING as $department => $extras) {
            $main = $this->sectionOf(self::MAP[$department]);

            foreach ($extras as $extra) {
                $mains[$this->sectionOf($extra)->id] = $main->id;
            }
        }

        return $mains;
    }

    /**
     * Пошивные участки — те, что приходят из 1С прямой таблицей.
     *
     * Только у них есть хвост: фурнитура и упаковка. Вышивка и нанесение
     * логотипов хвоста не имеют, там заказ заканчивается своей операцией.
     *
     * @return Collection<int, WorkshopSection>
     */
    public function sewingSections(): Collection
    {
        return collect(self::MAP)
            ->values()
            ->merge(array_merge(...array_values(self::EXTRA_SEWING)))
            ->unique(fn (array $target) => implode("|", $target))
            ->map(fn (array $target) => $this->findSection($target[0], $target[1]))
            ->values();
    }

    /**
     * Участок по паре [цех, участок] из констант этого класса.
     *
     * @param  array{0: string, 1: string}  $target
     *
     * @throws UnknownWorkshopSectionException если участка нет в справочнике базы
     */
    public function sectionOf(array $target): WorkshopSection
    {
        return $this->findSection($target[0], $target[1]);
    }

    /**
     * Участок-приёмник: сюда попадает всё, чей исполнитель ещё не выбран.
     *
     * @throws UnknownWorkshopSectionException если участка нет в справочнике базы
     */
    public function distributionSection(): WorkshopSection
    {
        [$workshopName, $sectionName] = self::FALLBACK;

        return $this->findSection($workshopName, $sectionName);
    }

    /**
     * Правило разбора подразделения «Логотипы, печать, вышивка».
     *
     * Есть вышивка или шеврон — вышивка, логотип или этикетка — логотипы,
     * иначе решить нечем. Годится ли заказ в план (спецификации, непонятные
     * работы), решает `ManualReviewScanner`, а не маршрут.
     *
     * @param  string[]  $workNames
     * @return array{0: string, 1: string}|null
     */
    private function resolveLogoDepartment(array $workNames): ?array
    {
        if ($workNames === []) {
            return null;
        }

        if ($this->containsAny($workNames, self::EMBROIDERY_WORDS)) {
            return self::EMBROIDERY_TARGET;
        }

        if (self::logoEnabled() && $this->containsAny($workNames, [...self::LOGO_WORDS, self::LABEL_WORD])) {
            return self::LOGO_TARGET;
        }

        return null;
    }

    /**
     * Встречается ли хотя бы одно из слов хотя бы в одном названии.
     *
     * @param  string[]  $workNames
     * @param  string[]  $words
     */
    private function containsAny(array $workNames, array $words): bool
    {
        foreach ($workNames as $name) {
            $lowered = mb_strtolower($name);

            foreach ($words as $word) {
                if (str_contains($lowered, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Весь справочник участков, прочитанный один раз.
     *
     * Раньше каждый поиск участка был отдельным запросом, а ищем мы их на
     * каждый заказ — сборка плана из восемнадцати заказов выливалась в сотню
     * запросов.
     *
     * @var Collection<int, WorkshopSection>|null
     */
    private ?Collection $sections = null;

    /**
     * @return Collection<int, WorkshopSection>
     */
    private function sections(): Collection
    {
        return $this->sections ??= WorkshopSection::with("workshop")->get();
    }

    private function findSection(string $workshopName, string $sectionName): WorkshopSection
    {
        $section = $this->sections()->first(
            fn (WorkshopSection $section) => $section->name === $sectionName
                && $section->workshop->name === $workshopName
        );

        if ($section === null) {
            throw new UnknownWorkshopSectionException(
                "Участок «{$sectionName}» цеха «{$workshopName}» не найден в справочнике"
            );
        }

        return $section;
    }
}
