<?php

namespace App\Support;

use App\Support\Exceptions\ProductNameException;

class ProductNameParser
{

    public const DEFAULT_CHARACTERISTIC = 'Базовая';

    public function parse(string $incomingProductName): ParsedProductName
    {
        $pos = strrpos($incomingProductName, ",");


       $characteristic = '';
       $nomenclature = $this->normalize($incomingProductName);

        if ($pos !== false) {
            $characteristic = $this->normalize(substr($incomingProductName, $pos + 1));
            $nomenclature = $this->normalize(substr($incomingProductName, 0, $pos));
        }

        if ($nomenclature === '') {
            throw new ProductNameException("Получен производственный заказ с пустой номенклатурой");
        }

        $characteristic = ($characteristic === '') ? self::DEFAULT_CHARACTERISTIC : $characteristic;


        return new ParsedProductName($nomenclature, $characteristic);

    }

    private function normalize(string $str): string
    {
        return preg_replace("/\s+/u", " ", trim($str));
    }

    /**
     * Название без размерной части.
     *
     * Запятая на конце обрезается вместе с пробелами: размер почти всегда
     * отделён запятой («Халат мужской Доктор, р.60-62/182-188»), и без этого
     * название осталось бы с висящей запятой.
     *
     * «р.» считается началом размера, только когда стоит отдельным словом: в
     * начале строки, после пробела или запятой. Иначе режется и конец слова —
     * «с бр.» (с брюками) превращалось в «с б», «кор.рукав» — в «ко»; на копии
     * базы 1С так калечилось 11 моделей из 1 716 (проверено 2026-09-25).
     *
     * Размер без «р.» («Брюки спортивные 46/170-176») отрезается, только
     * когда стоит в самом конце: у 145 моделей из 1 716 он записан так.
     * Требование «в конце» оберегает похожие числа внутри названия —
     * «zip 1/4», «ОЗ/25-26».
     */
    public function getNameProductWithoutSize(string $nomenclature): string
    {
        $name = preg_replace('/(^|[\s,])р\..*$/us', '', $nomenclature);
        $name = preg_replace('~[\s,]+\d{2,3}(-\d{2,3})?/\d{2,3}(-\d{2,3})?\s*$~u', '', $name);

        return trim($name, " \t\n\r\0\x0B,");
    }

}
