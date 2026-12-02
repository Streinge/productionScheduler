<?php

namespace Tests\Feature;

use App\Support\Import\FakeModeOrderSource;
use App\Support\Import\OneC\MsSqlOrderSource;
use App\Support\Import\PricedOrderSource;
use App\Support\Import\ProductionOrderSource;
use ReflectionProperty;
use Tests\TestCase;

class ImportSourceBindingTest extends TestCase
{
    public function testLiveSourceIsPricedByTheFiles(): void
    {
        config(['import.fake_mode' => false]);

        $this->assertInstanceOf(MsSqlOrderSource::class, $this->inner(app(ProductionOrderSource::class)));
    }

    public function testFakeModeIsPricedByTheFilesToo(): void
    {
        config(['import.fake_mode' => true]);

        $this->assertInstanceOf(FakeModeOrderSource::class, $this->inner(app(ProductionOrderSource::class)));
    }

    public function testOrderCardAlwaysReadsRawOneCDataEvenInFakeMode(): void
    {
        config(['import.fake_mode' => true]);
        $reader = app(\App\Support\Import\OrderCardReader::class);
        $source = (new ReflectionProperty($reader, 'source'))->getValue($reader);
        $this->assertInstanceOf(MsSqlOrderSource::class, $source);
    }

    private function inner(ProductionOrderSource $source): ProductionOrderSource
    {
        $this->assertInstanceOf(PricedOrderSource::class, $source);

        return (new ReflectionProperty(PricedOrderSource::class, 'source'))->getValue($source);
    }
}
