<?php

namespace Tests\Feature;

use App\Models\Nomenclature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NomenclatureSearchNameTest extends TestCase
{
    use RefreshDatabase;

    public function testSearchNameIsLowercasedOnCreate(): void
    {
        $nomenclature = Nomenclature::factory()->create(['name' => 'Костюм рабочий СОП Дока']);

        $this->assertSame('костюм рабочий соп дока', $nomenclature->fresh()->search_name);
    }

    public function testSearchNameHasYeInsteadOfYo(): void
    {
        $nomenclature = Nomenclature::factory()->create(['name' => 'Футболка ЧЁРНАЯ']);

        $this->assertSame('футболка черная', $nomenclature->fresh()->search_name);
    }

    public function testSearchNameFollowsRename(): void
    {
        $nomenclature = Nomenclature::factory()->create(['name' => 'Халат Аякс']);

        $nomenclature->update(['name' => 'Халат ПОВАР']);

        $this->assertSame('халат повар', $nomenclature->fresh()->search_name);
    }

    public function testSqliteLikeDoesNotFoldCyrillicSoSearchNameIsNeeded(): void
    {
        Nomenclature::factory()->create(['name' => 'Костюм Дока']);

        $this->assertSame(0, Nomenclature::where('name', 'like', '%дока%')->count());
        $this->assertSame(1, Nomenclature::where('search_name', 'like', '%дока%')->count());
    }
}
