<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Workshop;
use App\Enums\ProductivityUnit;
use App\Enums\WorkshopSectionSchedule;

class WorkshopSeeder extends Seeder
{
    const LENIN = "Цех Ленинский";
    const CHTZ = "Цех ЧТЗ";
    const AMZ = "Цех АМЗ";
    const KORKINO = "Цех Коркино";
    const SWITCH = "Распределение";

    /**
     * График по умолчанию для всех участков цеха.
     *
     * Ленинский работает 2/2 — швеи чередуются, производство не
     * останавливается, выходных в расчёте нет. Остальные цеха — пятидневка.
     */
    const WORKSHOP_SCHEDULES = [
        self::LENIN => WorkshopSectionSchedule::TwoByTwo,
        self::CHTZ => WorkshopSectionSchedule::Weekdays,
        self::AMZ => WorkshopSectionSchedule::Weekdays,
        self::KORKINO => WorkshopSectionSchedule::Weekdays,
        self::SWITCH => WorkshopSectionSchedule::Weekdays
    ];

    /**
     * Участки, чей график отличается от графика своего цеха.
     *
     * Нанесение логотипов и печать работают 5/2, хотя сам Ленинский — 2/2.
     */
    const SECTION_SCHEDULES = [
        self::LENIN => [
            "Участок нанесения логотипов" => WorkshopSectionSchedule::Weekdays,
            "Участок пошива легкой униформы" => WorkshopSectionSchedule::Weekdays
        ]
    ];

    /**
     * Якорь цикла 2/2 — дата, от которой отсчитываются рабочие смены.
     *
     * Нужен там, где 2/2 — цикл одного человека, а не чередование бригад:
     * на вышивке сейчас одна вышивальщица. Значение условное, реальное
     * проставит НПР в табеле; в расчёт длительности якорь пока не входит —
     * до появления табеля любой участок с 2/2 считается работающим ежедневно.
     */
    const SECTION_SCHEDULE_ANCHORS = [
        self::LENIN => [
            "Участок вышивки" => "2026-09-01"
        ]
    ];

    /**
     * Участки, чья производительность меряется не в рублях.
     *
     * У вышивки стоимости пошива нет: считать её смены по рублям не из чего,
     * зато в спецификации 1С лежит количество стежков.
     */
    const SECTION_PRODUCTIVITY_UNITS = [
        self::LENIN => [
            "Участок вышивки" => ProductivityUnit::Stitches
        ]
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        
        $workshops = [
            self::LENIN => "Ленинский",
            self::CHTZ => "ЧТЗ",
            self::AMZ => "АМЗ",
            self::KORKINO => "Коркино",
            self::SWITCH => "Распред"
        ];

        $workshopSections = [
            self::LENIN => [
                "Раскройный участок №1" => "Крой №1",
                "Раскройный участок №2" => "Крой №2",
                "Основной цех" => "Пошив",
                "Участок пошива легкой униформы" => "Медицина",
                "Фурнитурный участок" => "Фурнитура",
                "Участок влажно-тепловой обработки" => "ВТО",
                "Участок контроля качества" => "ОТК",
                "Участок вышивки" => "Вышивка",
                "Участок нанесения логотипов" => "Логотипы",
                "Участок упаковки" => "Упаковка",
                "Участок пошива головных уборов" => "Шапки",
                "Участок пошива парадной формы" => "Парадка"
            ],
            self::CHTZ => [
                "Основной цех" => "Пошив",
                "Раскройный участок" => "Крой",
                "Фурнитурный участок" => "Фурнитура",
                "Участок ВТО" => "ВТО",
                "Участок контроля качества" => "ОТК",
                "Участок упаковки" => "Упаковка"
            ],
            self::AMZ => [
                "Участок пошива трикотажных изделий" => "Трикотаж",
                "Раскройный трикотажный участок №1" => "КройТрик№1",
                "Раскройный трикотажный участок №2" => "КройТрик№2",
                "Фурнитурный трикотажный участок" => "ФурнТрик",
                "Участок ВТО трикотажных изделий" => "ТрикВТО",
                "Участок контроля качества трикотажных изделий" => "ТрикОТК",
                "Участок упаковки трикотажных изделий" => "УпакТрик",
                "Поток пошива спецодежды" => "Поток",
                "Раскройный участок спецодежды" => "СпецКрой",
                "Фурнитурный участок спецодежды" => "ФурнСпец",
                "Участок ВТО спецодежды" => "СпецВТО",
                "Участок контроля качества спецодежды" => "СпецОТК",
                "Участок упаковки спецодежды" => "УпакСпец"
            ],
            self::KORKINO => [
                "Участок пошива трикотажных изделий" => "Трикотаж",
                "Раскройный трикотажный участок №1" => "КройТрик№1",
                "Раскройный трикотажный участок №2" => "КройТрик№2",
                "Фурнитурный трикотажный участок" => "ФурнТрик",
                "Участок ВТО трикотажных изделий" => "ТрикВТО",
                "Участок контроля качества трикотажных изделий" => "ТрикОТК",
                "Участок упаковки трикотажных изделий" => "УпакТрик",
                "Поток пошива спецодежды" => "Поток",
                "Раскройный участок спецодежды" => "СпецКрой",
                "Фурнитурный участок спецодежды" => "ФурнСпец",
                "Участок ВТО спецодежды" => "СпецВТО",
                "Участок контроля качества спецодежды" => "СпецОТК",
                "Участок упаковки спецодежды" => "УпакСпец"

            ],
            self::SWITCH => [
                "Распределение" => "Распред"
            ]
        ];

        $workshopOrder = 10;
        foreach ($workshops as $workshopName => $workshopShortname) {
            $workshop = Workshop::withTrashed()->firstOrCreate(
                ['name' => $workshopName],
                ['short_name' => $workshopShortname, 'sort_order' => $workshopOrder]
            );

            $workshopSectionOrder = 10;
            foreach ($workshopSections[$workshopName] as $sectionName => $sectionShortName) {
                $schedule = self::SECTION_SCHEDULES[$workshopName][$sectionName]
                    ?? self::WORKSHOP_SCHEDULES[$workshopName];

                $scheduleAnchorDate = self::SECTION_SCHEDULE_ANCHORS[$workshopName][$sectionName] ?? null;

                $productivityUnit = self::SECTION_PRODUCTIVITY_UNITS[$workshopName][$sectionName]
                    ?? ProductivityUnit::Rubles;

                $workshop->sections()->withTrashed()->firstOrCreate(['name' => $sectionName],
                ['short_name' => $sectionShortName, 'sort_order' => $workshopSectionOrder,
                 'schedule' => $schedule, 'schedule_anchor_date' => $scheduleAnchorDate,
                 'productivity_unit' => $productivityUnit]
                );

                $workshopSectionOrder += 10;
            }
            $workshopOrder += 10;
        }
    }
}