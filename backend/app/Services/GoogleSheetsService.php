<?php

namespace App\Services;

use App\Models\User;
use App\Services\Google\GoogleAccount;
use App\Services\Google\MonthSheet;
use App\Services\Google\ReportTabUploader;
use App\Services\Google\SheetsClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Google Таблиці сервісу: персональні таблиці звітів працівників і спільна
 * таблиця планів. Фасад над App\Services\Google\*: акаунт (GoogleAccount),
 * клієнт API (SheetsClient), місячний аркуш (MonthSheet) і вивантаження
 * денної вкладки (ReportTabUploader).
 */
class GoogleSheetsService
{
    private readonly GoogleAccount $account;

    private readonly SheetsClient $client;

    public function __construct(private readonly ?string $spreadsheetId = null)
    {
        $this->account = new GoogleAccount;
        $this->client = new SheetsClient($this->account);
    }

    /**
     * Інстанс у контексті користувача: звіти йдуть лише в його персональну
     * таблицю; без неї вивантаження не налаштоване — глобального fallback немає.
     * Google-акаунт (OAuth-токен) при цьому один — адмінський.
     */
    public static function forUser(?User $user): self
    {
        return new self($user?->google_spreadsheet_id);
    }

    public function isConfigured(): bool
    {
        return $this->hasGoogleAccount() && $this->spreadsheetId();
    }

    private function spreadsheetId(): ?string
    {
        return $this->spreadsheetId;
    }

    /**
     * Створює порожню Google Таблицю для звітів користувача і дає йому
     * доступ редактора. Таблиця живе на Drive підключеного (адмінського)
     * акаунта — scope drive.file дозволяє керувати файлами, створеними
     * застосунком, зокрема й правами доступу.
     *
     * @return array{id: string, url: string}
     */
    public function createUserSpreadsheet(string $title, string $editorEmail): array
    {
        // Ланцюжок з ~10 запитів до Google легко перевищує 30-секундний ліміт PHP,
        // і фатальна помилка посеред процесу лишає недоформатовану таблицю-сироту.
        set_time_limit(0);

        $spreadsheetId = $this->client->request()
            ->post(SheetsClient::SHEETS_API, ['properties' => ['title' => $title]])
            ->throw()
            ->json('spreadsheetId')
            ?? throw new RuntimeException('Sheets не повернув ID створеної таблиці.');

        try {
            // sendNotificationEmail — користувач отримує лист із посиланням на свою таблицю.
            $this->client->request()
                ->post(SheetsClient::DRIVE_API."/{$spreadsheetId}/permissions?sendNotificationEmail=true", [
                    'role' => 'writer',
                    'type' => 'user',
                    'emailAddress' => $editorEmail,
                ])
                ->throw();

            $this->prepareMonthSheet($spreadsheetId, CarbonImmutable::now());
        } catch (Throwable $exception) {
            // Без доступу чи місячного аркуша таблиця не готова — не лишаємо сироту на Drive.
            $this->client->request()->delete(SheetsClient::DRIVE_API."/{$spreadsheetId}");

            throw $exception;
        }

        return ['id' => $spreadsheetId, 'url' => self::spreadsheetUrl($spreadsheetId)];
    }

    /**
     * ID таблиці з посилання виду docs.google.com/spreadsheets/d/{id}/…
     * або з голого ID; null, якщо рядок не схожий ні на те, ні на інше.
     */
    public static function extractSpreadsheetId(string $input): ?string
    {
        $input = trim($input);

        if (preg_match('~/spreadsheets/d/([A-Za-z0-9_-]{20,})~', $input, $matches)) {
            return $matches[1];
        }

        return preg_match('~^[A-Za-z0-9_-]{20,}$~', $input) ? $input : null;
    }

    /**
     * Перевіряє наявну таблицю користувача перед підключенням: підключений
     * акаунт має її бачити і мати право редагування (scope spreadsheets
     * покриває будь-яку таблицю, до якої акаунту надали доступ). Право запису
     * підтверджується no-op перейменуванням на поточну назву. Повертає назву.
     */
    public function verifyEditableSpreadsheet(string $spreadsheetId): string
    {
        $account = $this->accountEmail() ?? 'застосунку';

        $read = $this->client->request()
            ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}", ['fields' => 'properties.title']);

        if (! $read->successful()) {
            Log::warning("Google відмовив у читанні таблиці {$spreadsheetId}: HTTP {$read->status()} {$read->body()}");

            throw new RuntimeException($this->explainReadFailure($read, $account));
        }

        $title = (string) $read->json('properties.title');

        $write = $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => [[
                'updateSpreadsheetProperties' => [
                    'properties' => ['title' => $title],
                    'fields' => 'title',
                ],
            ]]]);

        if (! $write->successful()) {
            Log::warning("Google відмовив у записі в таблицю {$spreadsheetId}: HTTP {$write->status()} {$write->body()}");

            throw new RuntimeException(
                "Таблицю «{$title}» видно, але запис у неї заборонено — акаунту {$account} потрібен доступ саме редактора, а не глядача."
            );
        }

        return $title;
    }

    /**
     * Людська причина, чому Google не віддав таблицю: самим доступом
     * справа вирішується не завжди — Excel-файл на Drive чи корпоративна
     * заборона ділитися назовні дають відмову навіть при доступі «всім».
     */
    private function explainReadFailure(Response $response, string $account): string
    {
        $googleMessage = (string) $response->json('error.message');

        // Завантажений .xlsx відкривається в Google Таблицях, але Sheets API з ним не працює.
        if ($response->status() === 400 && str_contains($googleMessage, 'not supported for this document')) {
            return 'Це файл Excel (.xlsx), а не Google Таблиця — Google не дає працювати з ним через API. '
                .'Відкрийте його і виберіть «Файл → Зберегти як Google Таблицю», потім вставте посилання на нову таблицю '
                ."і дайте в ній доступ редактора акаунту {$account}.";
        }

        if ($response->status() === 404) {
            return 'Таблицю за цим посиланням не знайдено — скопіюйте адресу з рядка браузера, відкривши саму таблицю.';
        }

        if ($response->status() === 403) {
            return "Google не пускає акаунт {$account} до таблиці. Натисніть «Поділитися» і додайте саме цю адресу редактором. "
                .'Якщо таблиця на робочому (корпоративному) акаунті, доступ «усім, у кого є посилання» діє лише всередині компанії, '
                .'а ділитися із зовнішніми адресами може бути заборонено адміністратором — тоді створіть таблицю на особистому Gmail.';
        }

        return "Google не віддав таблицю (HTTP {$response->status()}".($googleMessage !== '' ? ": {$googleMessage}" : '').'). '
            ."Перевірте посилання і доступ редактора для акаунту {$account}.";
    }

    /**
     * Назва таблиці — для відображення стану інтеграції; null, якщо
     * таблицю видалили або доступ до неї втрачено.
     */
    public function spreadsheetTitle(string $spreadsheetId): ?string
    {
        $response = $this->client->request()
            ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}", ['fields' => 'properties.title']);

        return $response->successful() ? $response->json('properties.title') : null;
    }

    public static function spreadsheetUrl(string $spreadsheetId): string
    {
        return "https://docs.google.com/spreadsheets/d/{$spreadsheetId}/edit";
    }

    /**
     * Повністю перезаписує аркуш готовою сіткою клітинок (значення разом із
     * форматом) одним batchUpdate: очищення, розмір сітки, закріплення, дані.
     * Інших аркушів таблиці не чіпає — вона може бути спільною.
     *
     * @param  list<list<array<string, mixed>|object>>  $rows  клітинки у форматі CellData Sheets API
     * @param  array<int, int>  $columnWidths  ширина колонки в пікселях за індексом
     */
    public function replaceSheet(
        string $spreadsheetId,
        string $title,
        array $rows,
        int $frozenRows = 0,
        int $frozenColumns = 0,
        array $columnWidths = [],
        array $hiddenColumns = [],
    ): void {
        $this->client->withRetries("вивантаження аркуша «{$title}»", function () use ($spreadsheetId, $title, $rows, $frozenRows, $frozenColumns, $columnWidths, $hiddenColumns) {
            $existing = $this->client->sheetProperties($spreadsheetId);
            $sheetId = collect($existing)->first(fn (array $properties) => $properties['title'] === $title)['sheetId'] ?? null;

            if ($sheetId === null) {
                $sheetId = $this->client->request()->timeout(SheetsClient::LARGE_SHEET_TIMEOUT_SECONDS)
                    ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", [
                        'requests' => [['addSheet' => ['properties' => ['title' => $title]]]],
                    ])
                    ->throw()
                    ->json('replies.0.addSheet.properties.sheetId');
            }

            $rowCount = max(1, count($rows));
            $columnCount = max(1, ...array_map('count', $rows ?: [[]]));

            $requests = [
                // Спершу знімаємо закріплення: інакше зменшення сітки впирається в нього.
                ['updateSheetProperties' => [
                    'properties' => ['sheetId' => $sheetId, 'gridProperties' => ['frozenRowCount' => 0, 'frozenColumnCount' => 0]],
                    'fields' => 'gridProperties(frozenRowCount,frozenColumnCount)',
                ]],
                ['updateCells' => ['range' => ['sheetId' => $sheetId], 'fields' => '*']],
                ['updateSheetProperties' => [
                    'properties' => ['sheetId' => $sheetId, 'gridProperties' => [
                        'rowCount' => $rowCount + 1,
                        'columnCount' => $columnCount,
                    ]],
                    'fields' => 'gridProperties(rowCount,columnCount)',
                ]],
                ['updateCells' => [
                    'start' => ['sheetId' => $sheetId, 'rowIndex' => 0, 'columnIndex' => 0],
                    'rows' => array_map(fn (array $cells) => ['values' => $cells], $rows),
                    'fields' => 'userEnteredValue,userEnteredFormat,note',
                ]],
                ['updateSheetProperties' => [
                    'properties' => ['sheetId' => $sheetId, 'gridProperties' => [
                        'frozenRowCount' => $frozenRows,
                        'frozenColumnCount' => $frozenColumns,
                    ]],
                    'fields' => 'gridProperties(frozenRowCount,frozenColumnCount)',
                ]],
            ];

            foreach ($columnWidths as $index => $pixels) {
                $requests[] = ['updateDimensionProperties' => [
                    'range' => ['sheetId' => $sheetId, 'dimension' => 'COLUMNS', 'startIndex' => $index, 'endIndex' => $index + 1],
                    'properties' => ['pixelSize' => $pixels],
                    'fields' => 'pixelSize',
                ]];
            }

            // hiddenByUser, а не нульова ширина: службову колонку видно тим,
            // хто спеціально розгорне сусідні, і не видно всім іншим.
            foreach ($hiddenColumns as $index) {
                $requests[] = ['updateDimensionProperties' => [
                    'range' => ['sheetId' => $sheetId, 'dimension' => 'COLUMNS', 'startIndex' => $index, 'endIndex' => $index + 1],
                    'properties' => ['hiddenByUser' => true],
                    'fields' => 'hiddenByUser',
                ]];
            }

            $this->client->request()->timeout(SheetsClient::LARGE_SHEET_TIMEOUT_SECONDS)
                ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => $requests])
                ->throw();
        });
    }

    /**
     * Аркуш таким, яким його бачить людина: текст, нотатка і колір фону
     * кожної клітинки. Values-API тут замало — у плані день відмічають саме
     * заливкою клітинки, а коментар дня живе в нотатці.
     *
     * @return list<list<array{text: string, note: ?string, background: ?string}>>|null
     *                                                                                  null — такого аркуша в таблиці немає (перейменували чи видалили)
     */
    public function readSheet(string $spreadsheetId, string $title): ?array
    {
        return $this->client->withRetries("читання аркуша «{$title}»", function () use ($spreadsheetId, $title) {
            $exists = collect($this->client->sheetProperties($spreadsheetId))
                ->contains(fn (array $properties) => $properties['title'] === $title);

            if (! $exists) {
                return null;
            }

            // Саме userEnteredFormat, а не effectiveFormat: для незалитих
            // клітинок він просто відсутній, і відповідь на аркуш плану
            // виходить у рази меншою (їх там переважна більшість).
            $rows = $this->client->request()->timeout(SheetsClient::LARGE_SHEET_TIMEOUT_SECONDS)
                ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}", [
                    'ranges' => "'{$title}'",
                    'includeGridData' => 'true',
                    'fields' => 'sheets(data(rowData(values(formattedValue,note,userEnteredFormat/backgroundColor))))',
                ])
                ->throw()
                ->json('sheets.0.data.0.rowData') ?? [];

            return array_map(fn (array $row) => array_map(fn (array $cell) => [
                'text' => trim((string) ($cell['formattedValue'] ?? '')),
                'note' => isset($cell['note']) ? trim((string) $cell['note']) : null,
                'background' => $this->hexColor($cell['userEnteredFormat']['backgroundColor'] ?? null),
            ], $row['values'] ?? []), $rows);
        });
    }

    /**
     * Колір Google (частки одиниці) у звичний #rrggbb. Відсутня складова —
     * нуль: так задано в API, тож {"blue": 1} — це синій, а не білий.
     *
     * @param  array<string, float>|null  $color
     */
    private function hexColor(?array $color): ?string
    {
        if ($color === null) {
            return null;
        }

        return sprintf(
            '#%02x%02x%02x',
            (int) round(($color['red'] ?? 0) * 255),
            (int) round(($color['green'] ?? 0) * 255),
            (int) round(($color['blue'] ?? 0) * 255),
        );
    }

    /**
     * Чи підключено Google-акаунт (OAuth-ключі + разова авторизація) —
     * незалежно від того, чи вибрана таблиця для вивантаження.
     */
    public function hasGoogleAccount(): bool
    {
        return $this->account->isConnected();
    }

    public function hasClientCredentials(): bool
    {
        return $this->account->hasClientCredentials();
    }

    /** URL сторінки згоди Google для одноразової авторизації. */
    public function authorizationUrl(string $redirectUri, string $state): string
    {
        return $this->account->authorizationUrl($redirectUri, $state);
    }

    /** Обмінює code з callback на refresh_token і зберігає його. */
    public function storeAuthorizationCode(string $code, string $redirectUri): void
    {
        $this->account->storeAuthorizationCode($code, $redirectUri);
    }

    /**
     * Email підключеного (адмінського) Google-акаунта — його показуємо
     * користувачу як адресата доступу редактора при підключенні своєї таблиці.
     */
    public function accountEmail(): ?string
    {
        return $this->account->accountEmail();
    }

    /**
     * Готує в таблиці аркуш «Звіт за місяць MM» і прибирає порожні дефолтні
     * аркуші — див. MonthSheet::prepareMonthSheet().
     */
    public function prepareMonthSheet(string $spreadsheetId, CarbonImmutable $reportDate): void
    {
        (new MonthSheet($this->client))->prepareMonthSheet($spreadsheetId, $reportDate);
    }

    /**
     * Вивантажує Excel-звіт денною вкладкою в таблицю працівника.
     *
     * @return string URL створеної вкладки
     */
    public function uploadReportSheet(string $excelPath, string $sheetTitle, CarbonImmutable $reportDate): string
    {
        return (new ReportTabUploader($this->client))
            ->uploadReportSheet($this->spreadsheetId(), $excelPath, $sheetTitle, $reportDate);
    }

    /** Розносить таски денної вкладки по аркушу «Звіт за місяць MM». */
    public function syncMonthSheet(string $dayTitle, CarbonImmutable $reportDate): void
    {
        (new MonthSheet($this->client))->syncMonthSheet($this->spreadsheetId(), $dayTitle, $reportDate);
    }
}
