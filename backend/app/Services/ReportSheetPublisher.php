<?php

namespace App\Services;

use App\Models\Report;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Вивантаження готового звіту в Google Таблицю користувача: денна вкладка +
 * рознесення тасок по місячному аркушу.
 *
 * Винесено з джоби генерації окремо, щоб той самий шлях міг повторити
 * команда reports:sync-google — день, який не потрапив у таблицю через
 * тимчасову помилку Google, доливається без перегенерації всього звіту.
 */
class ReportSheetPublisher
{
    /**
     * Помилки не блокують звіт. Невдале вивантаження повертається окремо від
     * попереджень: саме за ним (Report::sheetUploadFailed()) монітор знаходить
     * звіти, які треба долити, а reports:sync-google їх доливає.
     *
     * @return array{0: ?string, 1: array<int, string>, 2: ?string} [URL вкладки, попередження, помилка вивантаження]
     */
    public function publish(Report $report, string $excelPath): array
    {
        // День без тасок у таблицю не йде: рознести в місячний аркуш нічого,
        // а денна вкладка лишилась би з порожньою таблицею тасок. Excel-файл
        // звіту при цьому нікуди не дівається.
        // Це свідомий пропуск, а не помилка вивантаження, тож іде звичайним
        // попередженням: монітор не має бачити в ньому інцидент.
        if ($report->hasNoTasks()) {
            return [null, ['тасок за день немає або не вистачає — денну вкладку в Google Таблицю не додано.'], null];
        }

        // Персональна таблиця користувача, за яким закріплений працівник звіту.
        $sheets = GoogleSheetsService::forUser($report->employee?->user);

        if (! $sheets->isConfigured()) {
            return [null, ['Google Таблицю не підключено (авторизація на /google/auth + персональна таблиця на сторінці «Інтеграції») — звіт не вивантажено.'], null];
        }

        $dayTitle = $report->report_date->format('d.m.Y');
        $reportDate = CarbonImmutable::parse($report->report_date->toDateString());

        try {
            $url = $sheets->uploadReportSheet($excelPath, $dayTitle, $reportDate);
        } catch (Throwable $exception) {
            Log::warning("Звіт #{$report->id} не вивантажено в Google Таблицю: {$exception->getMessage()}");

            return [null, [], mb_substr($exception->getMessage(), 0, 300)];
        }

        try {
            $sheets->syncMonthSheet($dayTitle, $reportDate);

            return [$url, [], null];
        } catch (Throwable $exception) {
            Log::warning("Таски звіту #{$report->id} не рознесено по місячному аркушу: {$exception->getMessage()}");

            return [$url, ['таски не записано в аркуш «Звіт за місяць»: '.mb_substr($exception->getMessage(), 0, 300)], null];
        }
    }
}
