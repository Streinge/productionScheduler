<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('logs:prune {--days= : Сколько дней хранить; по умолчанию из настройки} {--dry-run : Показать, что удалилось бы, ничего не удаляя}')]
#[Description('Удаляет старые файлы логов из storage/logs/output')]
class PruneLogs extends Command
{
    /** Имя дневного файла: sql-2026-09-20.log — дата стоит в конце. */
    private const FILE_PATTERN = "/-(\d{4}-\d{2}-\d{2})\.log$/";

    public function handle(): int
    {
        $days = $this->option("days") ?? config("logging.output_retention_days");

        // Пустое или бессмысленное значение означало бы «удалить всё», поэтому
        // лучше отказаться и сказать об этом вслух (см. вопрос 230).
        if (! is_numeric($days) || (int) $days < 1) {
            $this->error("Срок хранения задан неверно: " . var_export($days, true));

            return self::FAILURE;
        }

        $days = (int) $days;
        $directory = config("logging.output_path");

        if (! is_dir($directory)) {
            $this->info("Каталог логов не найден: {$directory}");

            return self::SUCCESS;
        }

        $keepFrom = CarbonImmutable::today()->subDays($days);
        $dryRun = (bool) $this->option("dry-run");

        $deleted = [];
        $freedBytes = 0;
        $skipped = 0;

        foreach (glob($directory . "/*.log") as $file) {
            if (! preg_match(self::FILE_PATTERN, basename($file), $matches)) {
                // Файл с незнакомым именем не трогаем: команда удаляет только
                // то, что сама умеет опознать по дате.
                $skipped++;

                continue;
            }

            $fileDate = CarbonImmutable::createFromFormat("Y-m-d", $matches[1])->startOfDay();

            if ($fileDate->greaterThanOrEqualTo($keepFrom)) {
                continue;
            }

            $size = filesize($file);

            if (! $dryRun && ! unlink($file)) {
                $this->error("Не удалось удалить: {$file}");

                return self::FAILURE;
            }

            $deleted[] = [basename($file), $fileDate->toDateString(), $this->humanSize($size)];
            $freedBytes += $size;
        }

        $this->info(
            ($dryRun ? "Удалилось бы" : "Удалено")
            . ": " . count($deleted) . ", освободилось " . $this->humanSize($freedBytes)
            . ". Хранятся файлы с " . $keepFrom->toDateString() . "."
        );

        if ($deleted !== []) {
            $this->table(["Файл", "Дата", "Размер"], $deleted);
        }

        if ($skipped > 0) {
            $this->warn("Пропущено файлов с неизвестным именем: {$skipped}");
        }

        return self::SUCCESS;
    }

    private function humanSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return "{$bytes} Б";
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . " КБ";
        }

        return round($bytes / 1024 / 1024, 1) . " МБ";
    }
}
