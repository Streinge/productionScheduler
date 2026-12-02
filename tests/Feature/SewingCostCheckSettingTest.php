<?php

namespace Tests\Feature;

use App\Support\Import\OneC\MsSqlSewingHistory;
use App\Support\Import\SewingHistory;
use Tests\TestCase;

class SewingCostCheckSettingTest extends TestCase
{
    public function testDateIsAugustFirst2025WhenNotSet(): void
    {
        $this->assertSame('2025-08-01', config('import.sewing_cost_check_since'));
    }

    public function testEnvExampleCarriesTheDate(): void
    {
        $this->assertMatchesRegularExpression(
            '/^IMPORT_SEWING_COST_CHECK_SINCE=2025-08-01\r?$/m',
            file_get_contents(base_path('.env.example'))
        );
    }

    public function testHistoryIsReadFromOneCOutsideTests(): void
    {
        $this->app->forgetInstance(SewingHistory::class);

        $this->assertInstanceOf(MsSqlSewingHistory::class, $this->app->make(SewingHistory::class));
    }
}
