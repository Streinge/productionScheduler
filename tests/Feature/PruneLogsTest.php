<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Tests\TestCase;

class PruneLogsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = storage_path("framework/testing/logs-" . uniqid());

        mkdir($this->directory, 0777, true);

        config(["logging.output_path" => $this->directory, "logging.output_retention_days" => 30]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . "/*") as $file) {
            unlink($file);
        }

        rmdir($this->directory);

        parent::tearDown();
    }

    public function testOldFilesAreDeletedAndRecentOnesKept(): void
    {
        $old = $this->makeLog("sql", CarbonImmutable::today()->subDays(31));
        $edge = $this->makeLog("sql", CarbonImmutable::today()->subDays(30));
        $fresh = $this->makeLog("onec", CarbonImmutable::today());

        $this->artisan("logs:prune")->assertSuccessful();

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($edge);
        $this->assertFileExists($fresh);
    }

    public function testDryRunDeletesNothing(): void
    {
        $old = $this->makeLog("http", CarbonImmutable::today()->subDays(90));

        $this->artisan("logs:prune", ["--dry-run" => true])->assertSuccessful();

        $this->assertFileExists($old);
    }

    public function testDaysOptionOverridesSetting(): void
    {
        $file = $this->makeLog("sql", CarbonImmutable::today()->subDays(5));

        $this->artisan("logs:prune", ["--days" => 3])->assertSuccessful();

        $this->assertFileDoesNotExist($file);
    }

    public function testFileWithUnknownNameIsNotTouched(): void
    {
        $foreign = $this->directory . "/laravel.log";
        file_put_contents($foreign, "не наш файл");

        $this->artisan("logs:prune")->assertSuccessful();

        $this->assertFileExists($foreign);
    }

    public function testBrokenRetentionSettingStopsTheCommand(): void
    {
        $file = $this->makeLog("sql", CarbonImmutable::today()->subYears(2));

        config(["logging.output_retention_days" => null]);

        $this->artisan("logs:prune")->assertFailed();

        $this->assertFileExists($file);
    }

    private function makeLog(string $channel, CarbonImmutable $date): string
    {
        $path = $this->directory . "/{$channel}-{$date->toDateString()}.log";

        file_put_contents($path, "строка лога");

        return $path;
    }
}
