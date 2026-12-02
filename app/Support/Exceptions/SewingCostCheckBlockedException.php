<?php

namespace App\Support\Exceptions;

use RuntimeException;

/**
 * Цену проверили, а строки заказа не записались: у него остались причины,
 * которые правятся в 1С. Цене тогда не к чему привязаться — всё откатывается,
 * и НПР видит, что мешает.
 */
class SewingCostCheckBlockedException extends RuntimeException
{
    /**
     * @param  string[]  $reasons  подписи оставшихся причин разбора
     */
    public function __construct(array $reasons)
    {
        parent::__construct(
            'Цена не сохранена: у заказа есть другие причины разбора — '
            . implode('; ', $reasons) . '. Исправьте их в 1С и проверьте цену снова.'
        );
    }
}
