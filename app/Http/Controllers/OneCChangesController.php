<?php

namespace App\Http\Controllers;

use App\Support\Import\OneCChangedOrders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Понятно» в окне «Заказы плана изменены в 1С»: окно прячется до следующего
 * входа, пока список тот же.
 */
class OneCChangesController extends Controller
{
    public function seen(Request $request, OneCChangedOrders $changed): RedirectResponse
    {
        $changed->markSeen($request);

        return back();
    }
}
