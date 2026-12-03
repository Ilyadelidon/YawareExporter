<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Services\ReportSheetPublisher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Доливає в Google Таблицю дні, які не потрапили туди через помилку на боці
 * Google. Звіт уже згенеровано — Excel лежить на диску, тож повторювати
 * повний прогін воркера (кілька хвилин у браузері) немає потреби.
 */
class SyncReportsToGoogle extends Command
{
    protected $signature = 'reports:sync-google
        {report?* : ID звітів; без аргументів — усі свіжі звіти з помилкою вивантаження}
        {--days=7 : За скільки останніх днів шукати такі звіти}';

    protected $description = 'Повторно вивантажує готові звіти в Google Таблицю';

    public function handle(ReportSheetPublisher $publisher): int
    {
        $reports = $this->reports();

        if ($reports->isEmpty()) {
            $this->info('Звітів для вивантаження не знайдено.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($reports as $report) {
            $label = "Звіт #{$report->id} за {$report->report_date->format('d.m.Y')}";

            // Явно вказаний день без тасок: вивантажувати нема чого, і це не
            // помилка — інакше команда завершувалась би невдачею на пропуску.
            if ($report->hasNoTasks()) {
                $this->info("{$label}: тасок за день немає — вивантаження не потрібне.");

                continue;
            }

            $excelFile = $report->excelFile();

            if (! $excelFile) {
                $this->error("{$label}: Excel-файл звіту не знайдено — потрібна повна перегенерація.");
                $failed++;

                continue;
            }

            [$url, $warnings, $uploadError] = $publisher->publish($report, $excelFile->absolutePath());

            foreach ($warnings as $warning) {
                $this->warn("{$label}: {$warning}");
            }

            if ($uploadError !== null) {
                $this->warn("{$label}: не вивантажено в Google Таблицю: {$uploadError}");
            }

            if (! $url) {
                $failed++;

                continue;
            }

            $this->applyResult($report, $url, $warnings);
            $this->info("{$label}: вивантажено — {$url}");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return Collection<int, Report>
     */
    private function reports(): Collection
    {
        $ids = array_filter((array) $this->argument('report'));

        if ($ids !== []) {
            return Report::with('employee.user')->whereIn('id', $ids)->get();
        }

        $since = CarbonImmutable::now()->subDays(max(1, (int) $this->option('days')));

        return Report::with('employee.user')
            ->where('status', Report::STATUS_COMPLETED)
            ->where('updated_at', '>=', $since)
            ->get()
            ->filter(fn (Report $report) => $report->sheetUploadFailed())
            ->values();
    }

    /**
     * Знімає зі звіту позначку невдалого вивантаження і ставить посилання на
     * вкладку — щоб у картці звіту не лишалось згадки про помилку, якої вже
     * немає. Решта попереджень лишається.
     *
     * @param  array<int, string>  $warnings
     */
    private function applyResult(Report $report, string $url, array $warnings): void
    {
        $kept = collect($report->warnings ?? [])
            ->merge($warnings)
            ->map(fn (string $line) => trim($line))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $report->update([
            'google_sheet_url' => $url,
            'sheet_upload_error' => null,
            'warnings' => $kept === [] ? null : $kept,
        ]);
    }
}
