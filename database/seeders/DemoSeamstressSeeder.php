<?php

namespace Database\Seeders;

use App\Models\Seamstress;
use Illuminate\Database\Seeder;

class DemoSeamstressSeeder extends Seeder
{
    public const COUNT = 38;

    /** Вышивальщица — без участка, как швеи; должность даёт назначить её на вышивку. */
    public const EMBROIDERER_POSITION = 'Вышивальщица';

    private const EMBROIDERER_NAME = 'Кузьмина Вера';

    private const SURNAMES = [
        'Иванова', 'Петрова', 'Сидорова', 'Кузнецова', 'Смирнова', 'Попова', 'Васильева',
        'Морозова', 'Волкова', 'Соколова', 'Лебедева', 'Козлова', 'Новикова', 'Фёдорова',
        'Михайлова', 'Егорова', 'Павлова', 'Семёнова', 'Голубева', 'Виноградова'
    ];

    private const FIRST_NAMES = [
        'Анна', 'Мария', 'Ольга', 'Елена', 'Татьяна', 'Наталья', 'Ирина', 'Светлана',
        'Людмила', 'Галина', 'Валентина', 'Надежда', 'Марина', 'Юлия', 'Оксана'
    ];

    public function run(): void
    {
        for ($index = 0; $index < self::COUNT; $index++) {
            $ref = sprintf('de%030x', $index + 1);

            if (Seamstress::query()->where('onec_ref', $ref)->exists()) {
                continue;
            }

            $seamstress = new Seamstress();
            $seamstress->onec_ref = $ref;
            $seamstress->name = self::SURNAMES[$index % count(self::SURNAMES)].' '
                .self::FIRST_NAMES[($index * 7) % count(self::FIRST_NAMES)];
            $seamstress->position = 'Швея';
            $seamstress->save();
        }

        $ref = sprintf('de%030x', self::COUNT + 1);

        if (Seamstress::query()->where('onec_ref', $ref)->doesntExist()) {
            $embroiderer = new Seamstress();
            $embroiderer->onec_ref = $ref;
            $embroiderer->name = self::EMBROIDERER_NAME;
            $embroiderer->position = self::EMBROIDERER_POSITION;
            $embroiderer->save();
        }
    }
}
