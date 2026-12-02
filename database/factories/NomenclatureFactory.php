<?php

namespace Database\Factories;

use App\Models\Nomenclature;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use App\Enums\NomenclatureKind;
use App\Enums\Unit;
use App\Support\ProductNameParser;
/**
 * @extends Factory<Nomenclature>
 */
class NomenclatureFactory extends Factory
{
    protected $model = Nomenclature::class;

    public const RAW_NAMES = [
        'Китель парадный “Кадет” с отложным воротником р.44/164, темно-синий/красный',
        'Футболка василек кулирная гладь р.50,',
        'Белье нательное (футер с начесом) р.52-54/170-176,',
        'Костюм сварщика брезентовый, р.52-54/182-188, хаки',
        'Полукомбинезон рабочий Механик, р.48-50/170-176, темно-синий/василек',
        'Куртка утепленная Техник, р.56-58/182-188, серый/черный',
        'Костюм огнестойкий Энергетик, р.52-54/170-176, темно-синий',
        'Жилет сигнальный Дорожник, р.60-62/182-188, оранжевый',
        'Костюм мужской летний "Фарта" Крета, р.44-46/170-176, серый/черный/оранж',
        "Термобелье флисовое женское, р.40-42/158-164, серое",
        "Халат мужской Доктор, р.60-62/182-188, белый/голубой",
        "Костюм медицинский Ольга, р.48-50/170-176, синий",
        "Костюм Зимник с утепленными брюками, р.52-54/182-188, темно-синий/василек"
    ];

    private const MATERIALS = [
        'СТ1 темно-синий ш.150 плотность 210 г/м2',
        'Пуговица д20 черная 4отв',
        'Молния спираль-5 60см черная 2х замковая',
        'Нитки 45ЛЛ черные 5000 м',
        'Крета желтая ш.150 плотность 180 г/м2',
        'Спандбонд 60мкм ш. 3200 мм'
    ];

    public const SIZES = [
        ' р. 40-42/158-164',
        ' р. 40-42/170-176',
        ' р. 44-46/158-164',
        ' р. 44-46/170-176',
        ' р. 44-46/182-188',
        ' р. 48-50/158-164',
        ' р. 48-50/170-176',
        ' р. 48-50/182-188',
        ' р. 48-50/194-200',
        ' р. 52-54/170-176',
        ' р. 52-54/182-188',
        ' р. 52-54/194-200',
        ' р. 56-58/170-176',
        ' р. 56-58/182-188',
        ' р. 56-58/194-200',
        ' р. 60-62/170-176',
        ' р. 60-62/182-188',
        ' р. 60-62/194-200'
    ];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $raw_name = $this->faker->randomElement(self::RAW_NAMES);

        $parser = new ProductNameParser();
        $productNameParser = $parser->parse($raw_name);

        return [
            'name' => $productNameParser->nomenclature,
            'sku' => Str::upper($this->faker->lexify('???')) . $this->faker->numerify('###'),
            'kind' => NomenclatureKind::Product,
            'unit' => Unit::Piece
        ];
    }

    public function material(): static
    {
        return $this->state(
            fn () => [
                'name' => $this->faker->randomElement(self::MATERIALS),
                'kind' => NomenclatureKind::Material,
                'unit' => $this->faker->randomElement([Unit::Meter, Unit::Piece])
            ]
        );
    }

}
