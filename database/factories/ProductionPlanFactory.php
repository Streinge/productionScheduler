<?php

namespace Database\Factories;

use App\Enums\OrderType;
use App\Enums\ProductivityOperation;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\ProductionOrderItem;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\ProductNameParser;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Collection;

/**
 * @extends Factory<ProductionPlan>
 */
class ProductionPlanFactory extends Factory
{
    /** Сколько заказов раскладывается по рабочим участкам. */
    const ORDERS_COUNT = 30;

    /** Демо-заказы без исполнителя для проверки нераспределённой очереди. */
    const DISTRIBUTION_ORDERS_COUNT = 3;

    /** Стартовые проценты хвоста: фурнитура и упаковка, в сумме прежние +20%. */
    const TAIL_PERCENT = 10;

    /**
     * Сколько менеджеров ведёт заказы плана.
     *
     * Без этого фабрика заводила бы по менеджеру на заказ, и легенда цветов на
     * диаграмме разрасталась бы до числа заказов.
     */
    const MANAGERS_COUNT = 5;

    const EMBROIDERY_WORKS = ["Вышивка", "Услуга вышивки", "Шеврон именной", "Шеврон на велкро"];

    const EMBROIDERY_STITCHES = [4000, 18000];

    const EMBROIDERY_PRODUCTIVITY = 1344000;

    const LOGO_PRODUCTIVITY = 2000;

    const LOGO_WORKS = [
        "Нанесение логотипа" => [30, 100],
        "Этикетка большая" => [0.1, 1.5],
        "Термоэтикетка маркировка" => [0.1, 1.5]
    ];

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Справочник подразделений требует засеянных цехов — в тестах перед
        // фабрикой нужен $this->seed(WorkshopSeeder::class), иначе он бросит
        // UnknownWorkshopSectionException.
        $departments = new DepartmentMap();

        $this->fillProductivity($departments);

        $orders = $this->makeOrders($departments);

        return [
            "plan_title" => "Plan" . now()->toDateTimeString(),
            "approved_at" => null,
            // Укладка живёт в билдере: демо-данные и боевые заказы считаются
            // одним кодом, иначе два расчёта разъедутся молча.
            "contents_plan" => app(ProductionPlanBuilder::class)->build($orders),
            "is_current" => false,
            "user_id" => User::factory(),
            "approved_by_id" => null,
            "base_plan_id" => null
        ];
    }

    public function current(): static
    {
        return $this->state(["is_current" => true]);
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            "approved_at" => now(),
            "approved_by_id" => User::factory(),
        ]);
    }

    /**
     * Заказы плана: часть на рабочих участках, часть без исполнителя.
     *
     * @return Collection<int, ProductionOrder>
     */
    private function makeOrders(DepartmentMap $departments): Collection
    {
        $managers = User::factory(self::MANAGERS_COUNT)->create();

        $orders = ProductionOrder::factory(self::ORDERS_COUNT)
            ->recycle($departments->workingSections())
            ->recycle($managers)
            ->create()
            ->concat(
                // Заказы без исполнителя: в 1С это «Распределение», «Резерв» и
                // всё нераспознанное. Раскладывает их руками НПР.
                ProductionOrder::factory(self::DISTRIBUTION_ORDERS_COUNT)
                    ->for($departments->distributionSection())
                    ->recycle($managers)
                    ->create()
            );

        $embroidery = $departments->resolve(DepartmentMap::LOGO_DEPARTMENT, ["Вышивка"]);
        $logo = $departments->sectionOf(DepartmentMap::LOGO_TARGET);

        $orders->each(function (ProductionOrder $order) use ($embroidery, $logo) {
            if ($order->workshop_section_id === $embroidery->id) {
                $order->update(['order_type' => OrderType::Embroidery]);
                $name = $this->faker->randomElement(self::EMBROIDERY_WORKS);
                $this->fillWork($order, $name, $this->faker->numberBetween(...self::EMBROIDERY_STITCHES));

                return;
            }

            if ($order->workshop_section_id === $logo->id) {
                $order->update(['order_type' => OrderType::Logo]);
                $name = $this->faker->randomElement(array_keys(self::LOGO_WORKS));
                [$min, $max] = self::LOGO_WORKS[$name];
                $this->fillWork($order, $name, $this->faker->randomFloat(2, $min, $max));

                return;
            }

            $this->fillItems($order);
        });

        return $orders;
    }

    private function fillWork(ProductionOrder $order, string $name, float $sewingCost): void
    {
        $product = Product::factory()->create([
            "nomenclature_id" => Nomenclature::factory()->create(["name" => $name])->id,
            "product_characteristic_name" => ProductNameParser::DEFAULT_CHARACTERISTIC
        ]);

        ProductSewingCost::factory()->actual()->create([
            "product_id" => $product->id,
            "sewing_cost" => $sewingCost
        ]);

        ProductionOrderItem::factory()->create([
            "production_order_id" => $order->id,
            "product_id" => $product->id
        ]);
    }

    /**
     * Позиции заказа: одно изделие одного цвета в нескольких размерах.
     *
     * Ровно то, что считается однородным заказом: разные артикулы или цвета
     * ушли бы на разбор НПР и в план не попали.
     */
    private function fillItems(ProductionOrder $order): void
    {
        $parser = new ProductNameParser();
        $parsed = $parser->parse($this->faker->randomElement(NomenclatureFactory::RAW_NAMES));
        $nameWithoutSize = $parser->getNameProductWithoutSize($parsed->nomenclature);

        $sizes = $this->faker->randomElements(
            NomenclatureFactory::SIZES,
            $this->faker->numberBetween(1, 5)
        );

        $first = Nomenclature::factory()->create([
            "name" => $nameWithoutSize . array_shift($sizes)
        ]);

        $nomenclatures = collect([$first])->merge(
            collect($sizes)->map(fn (string $size) => Nomenclature::factory()->create([
                "sku" => $first->sku,
                "name" => $nameWithoutSize . $size
            ]))
        );

        $characteristic = $this->faker->safeColorName() . "/" . $this->faker->safeColorName();
        $sewingCost = $this->faker->randomElement(range(120, 900, 10));

        $nomenclatures->each(function (Nomenclature $nomenclature) use ($order, $characteristic, $sewingCost) {
            $product = Product::factory()->create([
                "nomenclature_id" => $nomenclature->id,
                "product_characteristic_name" => $characteristic
            ]);

            ProductSewingCost::factory()->actual()->create([
                "product_id" => $product->id,
                "sewing_cost" => $sewingCost
            ]);

            ProductionOrderItem::factory()->create([
                "production_order_id" => $order->id,
                "product_id" => $product->id
            ]);
        });
    }

    /**
     * Производительность всем рабочим участкам: без неё билдер не соберёт план.
     */
    private function fillProductivity(DepartmentMap $departments): void
    {
        $sewingSections = $departments->sewingSections()->keyBy("id");
        $fixed = [
            $departments->resolve(DepartmentMap::LOGO_DEPARTMENT, ["Вышивка"])->id => self::EMBROIDERY_PRODUCTIVITY,
            $departments->sectionOf(DepartmentMap::LOGO_TARGET)->id => self::LOGO_PRODUCTIVITY
        ];

        foreach ($departments->workingSections() as $section) {
            $this->fillOperation($section, ProductivityOperation::Sewing, productivity: $fixed[$section->id] ?? null);

            if (! $sewingSections->has($section->id)) {
                continue;
            }

            foreach (ProductivityOperation::tail() as $operation) {
                $this->fillOperation($section, $operation, self::TAIL_PERCENT);
            }
        }
    }

    private function fillOperation(
        WorkshopSection $section,
        ProductivityOperation $operation,
        ?int $percent = null,
        ?int $productivity = null
    ): void {
        if (WorkshopSectionAverageProductivity::actualFor($section->id, $operation) !== null) {
            return;
        }

        $row = WorkshopSectionAverageProductivity::factory()->for($section)->actual();

        $row = $percent === null
            ? $row->operation($operation)
            : $row->percent($operation, $percent);

        if ($productivity !== null) {
            $row = $row->state(["productivity" => $productivity]);
        }

        $row->create();
    }
}
