<?php

namespace App\Services\Google;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Вивантаження Excel-звіту денною вкладкою: файл конвертується на Drive у
 * тимчасову Google-таблицю, її аркуш копіюється в таблицю працівника.
 */
class ReportTabUploader
{
    public function __construct(private readonly SheetsClient $client) {}

    /**
     * Додає звіт вкладкою в цільову Google Таблицю: Excel-файл конвертується
     * у тимчасову Google-таблицю на Drive, її аркуш копіюється в цільову
     * (зі збереженням формул і форматування), тимчасовий файл видаляється.
     * Вкладка з тією ж назвою (перегенерований звіт) замінюється.
     *
     * @return string URL створеної вкладки
     */
    public function uploadReportSheet(string $spreadsheetId, string $excelPath, string $sheetTitle, CarbonImmutable $reportDate): string
    {
        // Знімок вкладок до вивантаження робиться один раз на всі спроби: якщо
        // Google встиг створити копію, але відповів помилкою, вона лишиться
        // в таблиці як «зайва» вкладка — і буде видалена після успішної спроби.
        $knownSheetIds = null;

        return $this->client->withRetries("вивантаження вкладки «{$sheetTitle}»", function () use ($spreadsheetId, $excelPath, $sheetTitle, $reportDate, &$knownSheetIds) {
            $knownSheetIds ??= array_column($this->client->sheetProperties($spreadsheetId), 'sheetId');

            $tempFileId = $this->convertExcelToTempSpreadsheet($excelPath, $sheetTitle);

            try {
                $sourceSheet = $this->client->sheetProperties($tempFileId)[0]
                    ?? throw new RuntimeException('Тимчасова таблиця не містить жодного аркуша.');

                $copiedSheetId = $this->client->request()
                    ->post(SheetsClient::SHEETS_API."/{$tempFileId}/sheets/{$sourceSheet['sheetId']}:copyTo", [
                        'destinationSpreadsheetId' => $spreadsheetId,
                    ])
                    ->throw()
                    ->json('sheetId');

                $this->placeCopiedSheet(
                    $spreadsheetId,
                    $copiedSheetId,
                    $sheetTitle,
                    $reportDate,
                    $knownSheetIds,
                    trim((string) $sourceSheet['title']),
                );

                return "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/edit#gid={$copiedSheetId}";
            } finally {
                $this->deleteTempFile($tempFileId);
            }
        });
    }

    /**
     * Завантажує Excel на Drive з конвертацією в Google Sheets (resumable upload,
     * бо звичайний multipart вимагає multipart/related, якого немає в Http-клієнті).
     *
     * @return string ID створеного файлу на Drive
     */
    private function convertExcelToTempSpreadsheet(string $excelPath, string $name): string
    {
        $contentType = str_ends_with(strtolower($excelPath), '.xlsx')
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'application/vnd.ms-excel';

        $uploadUrl = $this->client->request()
            ->withHeaders(['X-Upload-Content-Type' => $contentType])
            ->post(SheetsClient::DRIVE_UPLOAD_API.'?uploadType=resumable', [
                'name' => "yaware-tmp-{$name}",
                'mimeType' => 'application/vnd.google-apps.spreadsheet',
            ])
            ->throw()
            ->header('Location');

        if (! $uploadUrl) {
            throw new RuntimeException('Drive не повернув URL сесії завантаження.');
        }

        return Http::withToken($this->client->accessToken())
            ->withBody(file_get_contents($excelPath), $contentType)
            ->send('PUT', $uploadUrl)
            ->throw()
            ->json('id') ?? throw new RuntimeException('Drive не повернув ID сконвертованого файлу.');
    }

    /**
     * Перейменовує скопійований аркуш на дату звіту і ставить його на місце
     * серед вкладок-дат; стару вкладку з такою ж назвою видаляє. Разом з нею
     * прибирає копії, що лишились від невдалих спроб (див. $knownSheetIds).
     *
     * @param  array<int, int>  $knownSheetIds  вкладки, що були в таблиці до вивантаження
     * @param  string  $sourceTitle  назва аркуша-джерела: копія Google завжди містить її в назві
     */
    private function placeCopiedSheet(
        string $spreadsheetId,
        int $copiedSheetId,
        string $title,
        CarbonImmutable $reportDate,
        array $knownSheetIds = [],
        string $sourceTitle = '',
    ): void {
        $requests = [];
        $insertIndex = null;
        $year = $reportDate->year;

        foreach ($this->client->sheetProperties($spreadsheetId) as $properties) {
            if ($properties['sheetId'] === $copiedSheetId) {
                continue;
            }

            if (trim($properties['title']) === $title) {
                $requests[] = ['deleteSheet' => ['sheetId' => $properties['sheetId']]];
                $insertIndex ??= $properties['index'];

                continue;
            }

            if ($this->isStrayCopy($properties, $knownSheetIds, $sourceTitle)) {
                $requests[] = ['deleteSheet' => ['sheetId' => $properties['sheetId']]];

                continue;
            }

            $key = SheetsClient::sheetSortKey($properties['title'], $year);

            if ($key && $insertIndex === null && $key->greaterThan($reportDate->startOfDay())) {
                $insertIndex = $properties['index'];
            }
        }

        $requests[] = [
            'updateSheetProperties' => [
                'properties' => ['sheetId' => $copiedSheetId, 'title' => $title]
                    + ($insertIndex !== null ? ['index' => $insertIndex] : []),
                'fields' => $insertIndex !== null ? 'title,index' : 'title',
            ],
        ];

        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => $requests])
            ->throw();
    }

    /**
     * Слід невдалої спроби: вкладки не було до вивантаження, це не наша щойно
     * скопійована вкладка (перевірено вище) і назву їй дав Google при
     * копіюванні («Копія <аркуш-джерело>» — префікс залежить від мови акаунта,
     * тому шукаємо саме назву джерела).
     *
     * @param  array{sheetId: int, index: int, title: string}  $properties
     * @param  array<int, int>  $knownSheetIds
     */
    private function isStrayCopy(array $properties, array $knownSheetIds, string $sourceTitle): bool
    {
        return $sourceTitle !== ''
            && ! in_array($properties['sheetId'], $knownSheetIds, true)
            && str_contains(trim($properties['title']), $sourceTitle);
    }

    /**
     * Тимчасова копія на Drive потрібна лише на час конвертації. Її видалення
     * не має зривати вже успішне вивантаження: у найгіршому разі на Drive
     * лишиться файл-сирота, і про це буде запис у журналі.
     */
    private function deleteTempFile(string $tempFileId): void
    {
        try {
            $this->client->request()->delete(SheetsClient::DRIVE_API."/{$tempFileId}");
        } catch (Throwable $exception) {
            Log::warning("Тимчасовий файл Drive {$tempFileId} не видалено: {$exception->getMessage()}");
        }
    }
}
