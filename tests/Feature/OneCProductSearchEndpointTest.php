<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ProductSearch\OneC\MsSqlProductCatalog;
use App\Support\ProductSearch\OneCProduct;
use App\Support\ProductSearch\OneCProductCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class OneCProductSearchEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function testCatalogIsBoundToSqlServer(): void
    {
        $this->assertInstanceOf(MsSqlProductCatalog::class, app(OneCProductCatalog::class));
    }

    public function testFoundByWordsIsReported(): void
    {
        $this->fakeCatalog(byPhrase: [], byWords: [new OneCProduct('a1b2', 'Костюм Дока летний', 'КОС930', null)]);

        $this->actingAs($this->manager())
            ->getJson('/products/search-1c?q=' . urlencode('Костюм мужской Дока'))
            ->assertOk()
            ->assertJsonPath('byWords', true)
            ->assertJsonPath('items.0.ref', 'a1b2')
            ->assertJsonPath('items.0.name', 'Костюм Дока летний')
            ->assertJsonPath('items.0.sewingCost', null);
    }

    public function testNameIsShownWithoutSize(): void
    {
        $this->fakeCatalog(byPhrase: [new OneCProduct('a1b2', 'Халат медицинский (Пульс) р.40-42/170-176', 'ХАЛ004', 66.0)]);

        $this->actingAs($this->manager())
            ->getJson('/products/search-1c?q=' . urlencode('халат'))
            ->assertOk()
            ->assertJsonPath('items.0.name', 'Халат медицинский (Пульс)')
            ->assertJsonPath('items.0.ref', 'a1b2');
    }

    public function testShortInputDoesNotGoToOneC(): void
    {
        $catalog = $this->fakeCatalog(byPhrase: [new OneCProduct('a1b2', 'Д', null, null)]);

        $this->actingAs($this->manager())
            ->getJson('/products/search-1c?q=д')
            ->assertOk()
            ->assertJsonCount(0, 'items');

        $this->assertSame(0, $catalog->calls);
    }

    public function testOneCUnavailableGives503WithMessage(): void
    {
        Log::spy();

        $this->app->instance(OneCProductCatalog::class, new class implements OneCProductCatalog
        {
            public function byPhrase(string $phrase, int $limit): Collection
            {
                throw new QueryException('onec', 'select 1', [], new \Exception('connection refused'));
            }

            public function byAllWords(array $words, int $limit): Collection
            {
                return new Collection();
            }

            public function byRef(string $ref): ?OneCProduct
            {
                return null;
            }

            public function byNameAndSku(string $name, string $sku): ?OneCProduct
            {
                return null;
            }
        });

        $this->actingAs($this->manager())
            ->getJson('/products/search-1c?q=' . urlencode('Дока'))
            ->assertStatus(503)
            ->assertJsonPath('message', 'База 1С сейчас недоступна, попробуйте позже.');

        Log::shouldHaveReceived('error')->once();
    }

    public function testUserWithoutRoleIsRefused(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/products/search-1c?q=' . urlencode('Дока'))
            ->assertForbidden();
    }

    private function manager(): User
    {
        return User::factory()->manager()->create();
    }

    /**
     * @param  OneCProduct[]  $byPhrase
     * @param  OneCProduct[]  $byWords
     */
    private function fakeCatalog(array $byPhrase = [], array $byWords = []): object
    {
        $catalog = new class($byPhrase, $byWords) implements OneCProductCatalog
        {
            public int $calls = 0;

            public function __construct(private array $byPhrase, private array $byWords) {}

            public function byPhrase(string $phrase, int $limit): Collection
            {
                $this->calls++;

                return new Collection($this->byPhrase);
            }

            public function byAllWords(array $words, int $limit): Collection
            {
                $this->calls++;

                return new Collection($this->byWords);
            }

            public function byRef(string $ref): ?OneCProduct
            {
                return null;
            }

            public function byNameAndSku(string $name, string $sku): ?OneCProduct
            {
                return null;
            }
        };

        $this->app->instance(OneCProductCatalog::class, $catalog);

        return $catalog;
    }
}
