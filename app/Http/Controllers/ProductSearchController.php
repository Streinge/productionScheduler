<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\Exceptions\OneCProductRefusedException;
use App\Support\ProductSearch\LocalProductPicker;
use App\Support\ProductSearch\LocalProductSearch;
use App\Support\ProductSearch\OneCProduct;
use App\Support\ProductSearch\OneCProductImporter;
use App\Support\ProductSearch\OneCProductSearch;
use App\Support\ProductNameParser;
use App\Support\ProductSearch\ProductSearchQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use PDOException;
use Illuminate\Database\QueryException;

class ProductSearchController extends Controller
{
    public const MIN_LENGTH = 2;

    public function local(Request $request, LocalProductSearch $search): JsonResponse
    {
        $query = $this->query($request);

        if (mb_strlen($query->phrase) < self::MIN_LENGTH) {
            return response()->json(['items' => []]);
        }

        return response()->json(['items' => $search->search($query)]);
    }

    /**
     * Строка выдачи — модель целиком (одна на артикул), поэтому название
     * показывается без размера: иначе в нём стоял бы размер того элемента,
     * что оказался самым дешёвым, и менеджер решил бы, что ему предлагают
     * именно этот размер. Заводится при выборе всё равно конкретный элемент
     * 1С — по `ref`, с полным названием.
     */
    public function oneC(Request $request, OneCProductSearch $search, ProductNameParser $names): JsonResponse
    {
        $query = $this->query($request);

        if (mb_strlen($query->phrase) < self::MIN_LENGTH) {
            return response()->json(['items' => [], 'byWords' => false]);
        }

        try {
            $found = $search->search($query);
        } catch (QueryException|PDOException $exception) {
            Log::error('Поиск номенклатуры в 1С не удался', ['query' => $query->phrase, 'error' => $exception->getMessage()]);

            return response()->json(['message' => 'База 1С сейчас недоступна, попробуйте позже.'], 503);
        }

        return response()->json([
            'items' => $found['items']
                ->map(fn (OneCProduct $product) => array_merge(
                    $product->toArray(),
                    ['name' => $names->getNameProductWithoutSize($product->name)]
                ))
                ->values(),
            'byWords' => $found['byWords']
        ]);
    }

    public function fromOneC(Request $request, OneCProductImporter $importer, ProductNameParser $names): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['required', 'string'],
            'sewingCost' => ['nullable', 'numeric', 'gt:0']
        ]);

        try {
            $product = $importer->import(
                $data['ref'],
                isset($data['sewingCost']) ? (float) $data['sewingCost'] : null,
                $request->user()
            );
        } catch (OneCProductRefusedException $exception) {
            return $this->refused($exception);
        } catch (QueryException|PDOException $exception) {
            Log::error('Чтение изделия из 1С не удалось', ['ref' => $data['ref'], 'error' => $exception->getMessage()]);

            return response()->json(['message' => 'База 1С сейчас недоступна, попробуйте позже.'], 503);
        }

        return response()->json(['item' => $this->shown($product, $names)]);
    }

    public function pickOurs(Request $request, Product $product, LocalProductPicker $picker, ProductNameParser $names): JsonResponse
    {
        $data = $request->validate([
            'sewingCost' => ['nullable', 'numeric', 'gt:0']
        ]);

        try {
            $item = $picker->pick(
                $product,
                isset($data['sewingCost']) ? (float) $data['sewingCost'] : null,
                $request->user()
            );
        } catch (OneCProductRefusedException $exception) {
            return $this->refused($exception);
        }

        return response()->json(['item' => $this->shown($item, $names)]);
    }

    /**
     * Выбранное изделие показывается моделью, без размера — так же, как в
     * выдаче поиска. В базе остаётся конкретный элемент с полным названием.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function shown(array $item, ProductNameParser $names): array
    {
        $item['name'] = $names->getNameProductWithoutSize($item['name']);

        return $item;
    }

    private function refused(OneCProductRefusedException $exception): JsonResponse
    {
        return response()->json([
            'message' => $exception->getMessage(),
            'needsCost' => $exception->needsCost
        ], 422);
    }

    private function query(Request $request): ProductSearchQuery
    {
        return ProductSearchQuery::of((string) $request->query('q', ''));
    }
}
