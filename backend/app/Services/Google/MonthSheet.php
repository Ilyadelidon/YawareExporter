<?php

namespace App\Services\Google;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Аркуш «Звіт за місяць MM» у персональній таблиці працівника: таски денних
 * вкладок рознесені по днях місяця формулами на час у денній вкладці.
 */
class MonthSheet
{
    // Місячний аркуш: колонка з назвами тасок і рядок підсумків у щойно створеному аркуші.
    private const MONTH_TASK_NAME_COLUMN_INDEX = 2; // C

    private const MONTH_FIRST_DATE_COLUMN_INDEX = 3; // D

    private const MONTH_TOTALS_ROW = 41;

    // Рядки під підсумком: відміна дня (зі зведення офлайну денної вкладки) і підсумок з нею.
    private const MONTH_CANCEL_LABEL = 'Відміна';

    private const MONTH_NET_LABEL = 'Загалом з відміною';

    // Рядок зведення офлайну в денній вкладці, з якого береться відміна дня:
    // уся відміна (особисте, перерва, світло, інше без пояснення, пропущене).
    private const DAY_CANCEL_LABELS = [
        'Відміна (особисте, перерва, світло, інше без коректного поясненя, пропущено)',
        // Звіти до 17.12.2026 — без «пропущено» в підписі (пропущене в сумі вже було).
        'Відміна (особисте, перерва, світло, інше без коректного поясненя)',
    ];

    // Підсумок дня: загальна активність мінус відміна.
    private const DAY_NET_LABEL_PREFIX = 'Підсумок загального часу з відміною';

    // У звітах старого формату — рядок відміни в робочі години.
    private const LEGACY_DAY_CANCEL_LABEL_PREFIX = 'Відміна (без пропущеного';

    public function __construct(private readonly SheetsClient $client) {}

    // Таблиця тасок у денній вкладці. Її розташування задає воркер, тож
    // координати беруться зі спільного з ним файла app/report-layout.json
    // (config yaware.layout): заголовок стоїть у рядку taskTableStartRowIndex + 1,
    // «№» — у колонці taskTableStartColumnIndex, далі назва, коментар і час.

    /** Колонка з назвами тасок (AA). */
    private function dayTaskNameColumn(): string
    {
        return SheetsClient::columnLetter((int) config('yaware.layout.taskTableStartColumnIndex') + 1);
    }

    /** Колонка з часом тасок (AC). */
    private function dayTaskTimeColumn(): string
    {
        return SheetsClient::columnLetter((int) config('yaware.layout.taskTableStartColumnIndex') + 3);
    }

    /**
     * Колонка з назвами рядків зведення офлайну (X): таблиця офлайн-активностей
     * починається там само, де зведення, а назва активності — її четверта колонка.
     */
    private function daySummaryLabelColumn(): string
    {
        return SheetsClient::columnLetter((int) config('yaware.layout.summaryStartColumnIndex') + 3);
    }

    /** Колонка з часом у рядках зведення офлайну (AA). */
    private function daySummaryValueColumn(): string
    {
        return SheetsClient::columnLetter((int) config('yaware.layout.summaryStartColumnIndex') + 6);
    }

    /** Перший рядок з таскою — одразу під заголовком таблиці (5). */
    private function dayTaskFirstRow(): int
    {
        return (int) config('yaware.layout.taskTableStartRowIndex') + 2;
    }

    /**
     * Готує в таблиці аркуш «Звіт за місяць MM» поточного місяця (той самий
     * формат, що будує syncMonthSheet у наявній таблиці) і прибирає порожні
     * дефолтні аркуші («Аркуш1»), щоб таблиця одразу мала робочий вигляд.
     */
    public function prepareMonthSheet(string $spreadsheetId, CarbonImmutable $reportDate): void
    {
        $monthTitle = 'Звіт за місяць '.$reportDate->format('m');
        $existing = $this->client->sheetProperties($spreadsheetId);

        $monthSheetId = collect($existing)
            ->first(fn (array $properties) => trim($properties['title']) === $monthTitle)['sheetId']
            ?? $this->createMonthSheet($spreadsheetId, $monthTitle, $reportDate);

        // Дефолтний аркуш нової таблиці порожній і без даних — видаляємо;
        // аркуші з даними (raw A1 непорожній) не чіпаємо.
        $deleteRequests = [];

        foreach ($existing as $properties) {
            if ($properties['sheetId'] === $monthSheetId || ! preg_match('/^(Аркуш|Sheet|Лист)\s?\d+$/ui', trim($properties['title']))) {
                continue;
            }

            $values = $this->client->request()
                ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}/values/".rawurlencode("'{$properties['title']}'!A1:Z20"))
                ->throw()
                ->json('values');

            if (empty($values)) {
                $deleteRequests[] = ['deleteSheet' => ['sheetId' => $properties['sheetId']]];
            }
        }

        if ($deleteRequests !== []) {
            $this->client->request()
                ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => $deleteRequests])
                ->throw();
        }
    }

    /**
     * Розносить таски денної вкладки по аркушу «Звіт за місяць MM»:
     * таска, що вже є в колонці C, отримує формулу часу в колонку свого дня;
     * нова — займає перший вільний рядок. Аркуш місяця і колонка дати
     * створюються за потреби.
     */
    public function syncMonthSheet(string $spreadsheetId, string $dayTitle, CarbonImmutable $reportDate): void
    {
        $this->client->withRetries(
            'рознесення тасок по «'.$this->monthSheetTitle($reportDate).'»',
            fn () => $this->writeMonthSheet($spreadsheetId, $dayTitle, $reportDate),
        );
    }

    /** Звична назва місячного аркуша — без року, як у наявних таблицях. */
    private function monthSheetTitle(CarbonImmutable $reportDate): string
    {
        return 'Звіт за місяць '.$reportDate->format('m');
    }

    /**
     * Місячний аркуш саме цього року. Назва «Звіт за місяць 07» року не
     * містить, тож через рік той самий аркуш збирав би липень обох років.
     * Якщо аркуш з такою назвою вже зайнятий іншим роком (це видно з дат у
     * його шапці), місяць отримує власний — «Звіт за місяць 07.2027».
     *
     * @return array{0: string, 1: ?int, 2: ?array} [назва, sheetId або null — аркуша ще немає, уже прочитана сітка]
     */
    private function resolveMonthSheet(string $spreadsheetId, CarbonImmutable $reportDate): array
    {
        $plainTitle = $this->monthSheetTitle($reportDate);
        $datedTitle = $plainTitle.'.'.$reportDate->format('Y');

        $sheetIds = [];

        foreach ($this->client->sheetProperties($spreadsheetId) as $properties) {
            $sheetIds[trim($properties['title'])] = $properties['sheetId'];
        }

        if (isset($sheetIds[$datedTitle])) {
            return [$datedTitle, $sheetIds[$datedTitle], null];
        }

        if (! isset($sheetIds[$plainTitle])) {
            return [$plainTitle, null, null];
        }

        $grid = $this->readGrid($spreadsheetId, $plainTitle);
        $sheetYear = $this->monthSheetYear($grid[0] ?? []);

        if ($sheetYear === null || $sheetYear === $reportDate->year) {
            return [$plainTitle, $sheetIds[$plainTitle], $grid];
        }

        return [$datedTitle, null, null];
    }

    /** Рік, якому належить місячний аркуш, — за першою датою в його шапці. */
    private function monthSheetYear(array $header): ?int
    {
        foreach ($header as $index => $value) {
            if ($index >= self::MONTH_FIRST_DATE_COLUMN_INDEX && is_numeric($value)) {
                return CarbonImmutable::create(1899, 12, 30)->addDays((int) round((float) $value))->year;
            }
        }

        return null;
    }

    /**
     * Один прохід рознесення. Викликається з-під withRetries: усе, що змінює
     * структуру аркуша (нова колонка дати, додаткові рядки), спершу
     * перечитується з таблиці, тому повторний прохід нічого не дублює.
     */
    private function writeMonthSheet(string $spreadsheetId, string $dayTitle, CarbonImmutable $reportDate): void
    {
        $dayTasks = $this->dayTaskRows($spreadsheetId, $dayTitle);

        if ($dayTasks === []) {
            return;
        }

        [$monthTitle, $monthSheetId, $grid] = $this->resolveMonthSheet($spreadsheetId, $reportDate);

        $monthSheetId ??= $this->createMonthSheet($spreadsheetId, $monthTitle, $reportDate);
        $grid ??= $this->readGrid($spreadsheetId, $monthTitle);
        $serial = $this->excelSerial($reportDate);
        $dateColumn = $this->findDateColumn($grid[0] ?? [], $serial);

        if ($dateColumn === null) {
            $this->insertDateColumn($spreadsheetId, $monthSheetId, $monthTitle, $grid[0] ?? [], $serial);
            $grid = $this->readGrid($spreadsheetId, $monthTitle);
            $dateColumn = $this->findDateColumn($grid[0] ?? [], $serial)
                ?? throw new RuntimeException("Не вдалося додати колонку {$reportDate->format('d.m.Y')} в «{$monthTitle}».");
        }

        $totalsRow = $this->findTotalsRow($grid);
        // Рядки «Відміна» / «Загалом з відміною» на аркушах, створених до них, ще не підписані.
        $hasCancelRows = trim((string) ($grid[$totalsRow][0] ?? '')) === self::MONTH_CANCEL_LABEL;
        // Підсумки інших днів не переписуємо: у них може стояти посилання на денну вкладку.
        $existingNetRow = $hasCancelRows ? ($grid[$totalsRow + 1] ?? []) : [];
        [$existingRows, $freeRows] = $this->monthTaskRows($grid, $totalsRow);

        $newTaskCount = count(array_diff_key($dayTasks, $existingRows));
        $missingRows = $newTaskCount - count($freeRows);

        if ($missingRows > 0) {
            // Вільних рядків між тасками і підсумком не лишилось — розсуваємо.
            $this->client->request()
                ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => [[
                    'insertDimension' => [
                        'range' => [
                            'sheetId' => $monthSheetId,
                            'dimension' => 'ROWS',
                            'startIndex' => $totalsRow - 1,
                            'endIndex' => $totalsRow - 1 + $missingRows,
                        ],
                        'inheritFromBefore' => true,
                    ],
                ]]])
                ->throw();

            for ($i = 0; $i < $missingRows; $i++) {
                $freeRows[] = $totalsRow + $i;
            }

            $totalsRow += $missingRows;
        }

        $header = $grid[0] ?? [];
        $dateColumnLetter = SheetsClient::columnLetter($dateColumn);
        $lastDateColumnLetter = SheetsClient::columnLetter($this->lastDateColumn($header, $dateColumn));
        $spentColumn = $this->findSpentColumn($header);

        // Колонка дня повністю віддзеркалює денну вкладку: при перегенерації
        // звіту старі формули дня не повинні лишатися.
        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}/values/".rawurlencode("'{$monthTitle}'!{$dateColumnLetter}2:{$dateColumnLetter}".($totalsRow - 1)).':clear', (object) [])
            ->throw();

        $data = [];

        foreach ($dayTasks as $taskName => $dayRows) {
            $row = $existingRows[$taskName] ?? null;

            if ($row === null) {
                $row = array_shift($freeRows);
                $existingRows[$taskName] = $row;
                $nameColumnLetter = SheetsClient::columnLetter(self::MONTH_TASK_NAME_COLUMN_INDEX);
                $data[] = [
                    'range' => "'{$monthTitle}'!{$nameColumnLetter}{$row}",
                    'values' => [[$taskName]],
                ];

                if ($spentColumn !== null) {
                    $spentColumnLetter = SheetsClient::columnLetter($spentColumn);
                    $data[] = [
                        'range' => "'{$monthTitle}'!{$spentColumnLetter}{$row}",
                        'values' => [["=SUM(D{$row}:{$lastDateColumnLetter}{$row})"]],
                    ];
                }
            }

            // Кілька карток з однаковою назвою за день (робота над таскою
            // кількома проміжками) — один рядок місяця з сумою всіх.
            $references = array_map(
                fn (int $dayRow) => "'{$dayTitle}'!".$this->dayTaskTimeColumn().$dayRow,
                $dayRows,
            );

            $data[] = [
                'range' => "'{$monthTitle}'!{$dateColumnLetter}{$row}",
                'values' => [['='.implode('+', $references)]],
            ];
        }

        // Формули підсумків переписуються на весь діапазон тасок щоразу:
        // рядки, вставлені над підсумком, лежать уже за межею SUM(D2:D40) —
        // Sheets розширює діапазон лише при вставці всередину нього, тож дні,
        // таски яких потрапили в нові рядки, показували 0:00:00. Заразом
        // підсумок отримують і колонки дат, вставлені поза робочими днями.
        foreach ($header as $index => $value) {
            $isDate = $index >= self::MONTH_FIRST_DATE_COLUMN_INDEX && is_numeric($value);

            if ($isDate || $index === $spentColumn) {
                $letter = SheetsClient::columnLetter($index);
                $data[] = [
                    'range' => "'{$monthTitle}'!{$letter}{$totalsRow}",
                    'values' => [["=SUM({$letter}2:{$letter}".($totalsRow - 1).')']],
                ];
            }
        }

        // № тасок по порядку рядків — у колонці A.
        $taskRows = array_values($existingRows);
        sort($taskRows);
        foreach ($taskRows as $offset => $taskRow) {
            $data[] = ['range' => "'{$monthTitle}'!A{$taskRow}", 'values' => [[$offset + 1]]];
        }

        // Під підсумком — «Відміна» (з мінусом, з денної вкладки) і «Загалом з відміною».
        $cancelRow = $totalsRow + 1;
        $netRow = $totalsRow + 2;
        [$dayCancelRow, $dayNetRow] = $this->daySummaryRows($spreadsheetId, $dayTitle);
        $data[] = ['range' => "'{$monthTitle}'!A{$cancelRow}", 'values' => [[self::MONTH_CANCEL_LABEL]]];
        $data[] = ['range' => "'{$monthTitle}'!A{$netRow}", 'values' => [[self::MONTH_NET_LABEL]]];
        $data[] = [
            'range' => "'{$monthTitle}'!{$dateColumnLetter}{$cancelRow}",
            'values' => [[$dayCancelRow !== null ? "=-'{$dayTitle}'!".$this->daySummaryValueColumn().$dayCancelRow : '']],
        ];

        foreach ($header as $index => $value) {
            $isDate = $index >= self::MONTH_FIRST_DATE_COLUMN_INDEX && is_numeric($value);

            if ($isDate || $index === $spentColumn) {
                $letter = SheetsClient::columnLetter($index);
                if ($index === $spentColumn) {
                    $data[] = ['range' => "'{$monthTitle}'!{$letter}{$cancelRow}", 'values' => [["=SUM(D{$cancelRow}:{$lastDateColumnLetter}{$cancelRow})"]]];
                    $netFormula = "=SUM(D{$netRow}:{$lastDateColumnLetter}{$netRow})";
                } elseif ($index === $dateColumn && $dayNetRow !== null) {
                    $netFormula = "='{$dayTitle}'!".$this->daySummaryValueColumn().$dayNetRow;
                } elseif ($index !== $dateColumn && trim((string) ($existingNetRow[$index] ?? '')) !== '') {
                    continue;
                } else {
                    $netFormula = "={$letter}{$totalsRow}+{$letter}{$cancelRow}";
                }
                $data[] = ['range' => "'{$monthTitle}'!{$letter}{$netRow}", 'values' => [[$netFormula]]];
            }
        }

        if (! $hasCancelRows) {
            $this->formatCancelRows($spreadsheetId, $monthSheetId, $cancelRow, $spentColumn ?? $this->lastDateColumn($header, $dateColumn));
        }

        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}/values:batchUpdate", [
                'valueInputOption' => 'USER_ENTERED',
                'data' => $data,
            ])
            ->throw();
    }

    /**
     * Таски з таблиці денної вкладки: назва → номери рядків (для формул часу).
     * Однакова назва може стояти в кількох рядках — тоді рядків кілька, а не
     * лише останній: інакше час решти карток випадав з місячного аркуша.
     *
     * @return array<string, array<int, int>>
     */
    private function dayTaskRows(string $spreadsheetId, string $dayTitle): array
    {
        $nameColumn = $this->dayTaskNameColumn();
        $firstRow = $this->dayTaskFirstRow();

        $rows = $this->client->request()
            ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}/values/".rawurlencode("'{$dayTitle}'!{$nameColumn}{$firstRow}:{$nameColumn}".($firstRow + 60)))
            ->throw()
            ->json('values') ?? [];

        $tasks = [];

        foreach ($rows as $offset => $row) {
            $name = trim((string) ($row[0] ?? ''));

            // Таски йдуть підряд з першого рядка таблиці; порожня клітинка або
            // підсумок — кінець списку. Без зупинки на порожньому рядку скан
            // доходив би до блоку офлайн-активностей нижче (він ділить колонку
            // з назвами тасок) і тягнув би його часи в місячний аркуш, коли
            // день згенеровано без тасок трекера і рядка «Час разом» немає.
            if ($name === '' || $name === 'Час разом') {
                break;
            }

            $tasks[$name][] = $firstRow + $offset;
        }

        return $tasks;
    }

    /**
     * Рядок «Відміна (особисте, перерва, світло, інше…)» у зведенні офлайну денної
     * вкладки (у звітах старого формату — «Відміна (без пропущеного…)»), або
     * null — у вкладці його немає (день без офлайну або ще старіший звіт).
     * Другим — рядок підсумку загального часу з відміною (null у старіших звітах).
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function daySummaryRows(string $spreadsheetId, string $dayTitle): array
    {
        $column = $this->daySummaryLabelColumn();

        $rows = $this->client->request()
            ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}/values/".rawurlencode("'{$dayTitle}'!{$column}1:{$column}3000"))
            ->throw()
            ->json('values') ?? [];

        $cancelRow = null;
        $legacyRow = null;
        $netRow = null;

        foreach ($rows as $offset => $row) {
            $label = trim((string) ($row[0] ?? ''));

            if ($cancelRow === null && in_array($label, self::DAY_CANCEL_LABELS, true)) {
                $cancelRow = $offset + 1;
            }

            if ($netRow === null && str_starts_with($label, self::DAY_NET_LABEL_PREFIX)) {
                $netRow = $offset + 1;
            }

            if ($legacyRow === null && str_starts_with($label, self::LEGACY_DAY_CANCEL_LABEL_PREFIX)) {
                $legacyRow = $offset + 1;
            }
        }

        return [$cancelRow ?? $legacyRow, $netRow];
    }

    /**
     * Оформлення рядків «Відміна» і «Загалом з відміною»: жирні, час — тривалість,
     * «Загалом з відміною» — сірий, підпис на ширину A:C, як у рядку підсумків.
     */
    private function formatCancelRows(string $spreadsheetId, int $sheetId, int $cancelRow, int $lastColumn): void
    {
        $firstDateColumn = self::MONTH_FIRST_DATE_COLUMN_INDEX;
        $requests = [
            ['repeatCell' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => $cancelRow - 1, 'endRowIndex' => $cancelRow + 1, 'startColumnIndex' => 0, 'endColumnIndex' => $lastColumn + 1],
                'cell' => ['userEnteredFormat' => ['textFormat' => ['bold' => true]]],
                'fields' => 'userEnteredFormat.textFormat.bold',
            ]],
            ['repeatCell' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => $cancelRow - 1, 'endRowIndex' => $cancelRow + 1, 'startColumnIndex' => $firstDateColumn, 'endColumnIndex' => $lastColumn + 1],
                'cell' => ['userEnteredFormat' => ['numberFormat' => ['type' => 'TIME', 'pattern' => '[h]:mm:ss']]],
                'fields' => 'userEnteredFormat.numberFormat',
            ]],
            ['repeatCell' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => $cancelRow, 'endRowIndex' => $cancelRow + 1, 'startColumnIndex' => 0, 'endColumnIndex' => $lastColumn + 1],
                'cell' => ['userEnteredFormat' => ['backgroundColor' => ['red' => 0.937, 'green' => 0.937, 'blue' => 0.937]]],
                'fields' => 'userEnteredFormat.backgroundColor',
            ]],
        ];

        foreach ([$cancelRow, $cancelRow + 1] as $row) {
            $requests[] = ['mergeCells' => [
                'range' => ['sheetId' => $sheetId, 'startRowIndex' => $row - 1, 'endRowIndex' => $row, 'startColumnIndex' => 0, 'endColumnIndex' => $firstDateColumn],
                'mergeType' => 'MERGE_ALL',
            ]];
        }

        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => $requests])
            ->throw();
    }

    /**
     * Порожній аркуш місяця у форматі наявних: заголовок з робочими днями,
     * колонка «Витрачений час на задачу», рядок підсумків.
     *
     * @return int sheetId створеного аркуша
     */
    private function createMonthSheet(string $spreadsheetId, string $title, CarbonImmutable $reportDate): int
    {
        $weekdays = [];
        for ($day = $reportDate->startOfMonth(); $day->month === $reportDate->month; $day = $day->addDay()) {
            if ($day->isWeekday()) {
                $weekdays[] = $this->excelSerial($day);
            }
        }

        $firstDateColumn = self::MONTH_FIRST_DATE_COLUMN_INDEX;
        $spentColumn = $firstDateColumn + count($weekdays);
        $totalsRow = self::MONTH_TOTALS_ROW;

        // Позиція аркуша — за хронологією, після денних вкладок свого місяця.
        $insertIndex = null;
        $year = $reportDate->year;
        $monthKey = $reportDate->endOfMonth();
        foreach ($this->client->sheetProperties($spreadsheetId) as $properties) {
            $key = SheetsClient::sheetSortKey($properties['title'], $year);
            if ($key && $key->greaterThan($monthKey)) {
                $insertIndex = $properties['index'];
                break;
            }
        }

        $sheetId = $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => [[
                'addSheet' => [
                    'properties' => [
                        'title' => $title,
                        'gridProperties' => ['rowCount' => $totalsRow + 20, 'columnCount' => $spentColumn + 2],
                    ] + ($insertIndex !== null ? ['index' => $insertIndex] : []),
                ],
            ]]])
            ->throw()
            ->json('replies.0.addSheet.properties.sheetId');

        $header = array_merge(
            ['№', 'Посилання на задачу', 'Задача'],
            $weekdays,
            ['Витрачений час на задачу'],
        );

        $totals = ['Відпрацьований час за день/за місяць', '', ''];
        foreach ($weekdays as $offset => $serial) {
            $letter = SheetsClient::columnLetter($firstDateColumn + $offset);
            $totals[] = "=SUM({$letter}2:{$letter}".($totalsRow - 1).')';
        }

        // Загальний підсумок місяця в колонці «Витрачений час на задачу».
        $spentLetter = SheetsClient::columnLetter($spentColumn);
        $totals[] = "=SUM({$spentLetter}2:{$spentLetter}".($totalsRow - 1).')';

        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}/values:batchUpdate", [
                'valueInputOption' => 'USER_ENTERED',
                'data' => [
                    ['range' => "'{$title}'!A1", 'values' => [$header]],
                    ['range' => "'{$title}'!A{$totalsRow}", 'values' => [$totals]],
                ],
            ])
            ->throw();

        // Заливки як у наявних місячних аркушах: шапка і рядок підсумків —
        // жовті жирні, клітинка загального підсумку місяця — помаранчева.
        $yellow = ['red' => 1, 'green' => 1, 'blue' => 0];
        $orange = ['red' => 1, 'green' => 0.6, 'blue' => 0];

        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => [
                // Шапка — жовта, жирна (включно з колонкою «Витрачений час»).
                ['repeatCell' => [
                    'range' => ['sheetId' => $sheetId, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 0, 'endColumnIndex' => $spentColumn + 1],
                    'cell' => ['userEnteredFormat' => [
                        'backgroundColor' => $yellow,
                        'textFormat' => ['bold' => true],
                    ]],
                    'fields' => 'userEnteredFormat(backgroundColor,textFormat.bold)',
                ]],
                // Дати в заголовку — dd.mm.yyyy.
                ['repeatCell' => [
                    'range' => ['sheetId' => $sheetId, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => $firstDateColumn, 'endColumnIndex' => $spentColumn],
                    'cell' => ['userEnteredFormat' => [
                        'numberFormat' => ['type' => 'DATE', 'pattern' => 'dd.mm.yyyy'],
                    ]],
                    'fields' => 'userEnteredFormat.numberFormat',
                ]],
                // Час тасок і підсумків — тривалість (може перевищувати добу).
                ['repeatCell' => [
                    'range' => ['sheetId' => $sheetId, 'startRowIndex' => 1, 'endRowIndex' => $totalsRow, 'startColumnIndex' => $firstDateColumn, 'endColumnIndex' => $spentColumn + 1],
                    'cell' => ['userEnteredFormat' => ['numberFormat' => ['type' => 'TIME', 'pattern' => '[h]:mm:ss']]],
                    'fields' => 'userEnteredFormat.numberFormat',
                ]],
                // Рядок підсумків — жовтий жирний, загальний підсумок — помаранчевий.
                ['repeatCell' => [
                    'range' => ['sheetId' => $sheetId, 'startRowIndex' => $totalsRow - 1, 'endRowIndex' => $totalsRow, 'startColumnIndex' => 0, 'endColumnIndex' => $spentColumn],
                    'cell' => ['userEnteredFormat' => [
                        'backgroundColor' => $yellow,
                        'textFormat' => ['bold' => true],
                    ]],
                    'fields' => 'userEnteredFormat(backgroundColor,textFormat.bold)',
                ]],
                ['repeatCell' => [
                    'range' => ['sheetId' => $sheetId, 'startRowIndex' => $totalsRow - 1, 'endRowIndex' => $totalsRow, 'startColumnIndex' => $spentColumn, 'endColumnIndex' => $spentColumn + 1],
                    'cell' => ['userEnteredFormat' => ['backgroundColor' => $orange]],
                    'fields' => 'userEnteredFormat.backgroundColor',
                ]],
                ['mergeCells' => [
                    'range' => ['sheetId' => $sheetId, 'startRowIndex' => $totalsRow - 1, 'endRowIndex' => $totalsRow, 'startColumnIndex' => 0, 'endColumnIndex' => $firstDateColumn],
                    'mergeType' => 'MERGE_ALL',
                ]],
                // Ширини колонок як у наявній таблиці: «Задача» — 599 px, решта — стандартні 100.
                ['updateDimensionProperties' => [
                    'range' => ['sheetId' => $sheetId, 'dimension' => 'COLUMNS', 'startIndex' => self::MONTH_TASK_NAME_COLUMN_INDEX, 'endIndex' => self::MONTH_TASK_NAME_COLUMN_INDEX + 1],
                    'properties' => ['pixelSize' => 599],
                    'fields' => 'pixelSize',
                ]],
            ]])
            ->throw();

        return $sheetId;
    }

    /**
     * Вставляє колонку дати, зберігаючи хронологічний порядок заголовка
     * (потрібно для дат поза робочими днями або нового місяця).
     */
    private function insertDateColumn(string $spreadsheetId, int $sheetId, string $title, array $header, int $serial): void
    {
        $insertAt = null;
        $lastDateColumn = null;

        foreach ($header as $index => $value) {
            if ($index < self::MONTH_FIRST_DATE_COLUMN_INDEX || ! is_numeric($value)) {
                continue;
            }

            if ((int) round((float) $value) > $serial) {
                $insertAt = $index;
                break;
            }

            $lastDateColumn = $index;
        }

        $insertAt ??= $lastDateColumn !== null ? $lastDateColumn + 1 : self::MONTH_FIRST_DATE_COLUMN_INDEX;

        $this->client->request()
            ->post(SheetsClient::SHEETS_API."/{$spreadsheetId}:batchUpdate", ['requests' => [[
                'insertDimension' => [
                    'range' => [
                        'sheetId' => $sheetId,
                        'dimension' => 'COLUMNS',
                        'startIndex' => $insertAt,
                        'endIndex' => $insertAt + 1,
                    ],
                    'inheritFromBefore' => $insertAt > self::MONTH_FIRST_DATE_COLUMN_INDEX,
                ],
            ]]])
            ->throw();

        // Запис значення в діапазон — це values.update, тобто PUT: на POST за
        // цим URL Google відповідає HTML-сторінкою 400, а не помилкою API.
        $letter = SheetsClient::columnLetter($insertAt);
        $this->client->request()
            ->put(SheetsClient::SHEETS_API."/{$spreadsheetId}/values/".rawurlencode("'{$title}'!{$letter}1").'?valueInputOption=USER_ENTERED', [
                'values' => [[$serial]],
            ])
            ->throw();
    }

    /**
     * @return array{0: array<string, int>, 1: array<int, int>} [назва таски → рядок, вільні рядки]
     */
    private function monthTaskRows(array $grid, int $totalsRow): array
    {
        $existing = [];
        $free = [];

        for ($row = 2; $row < $totalsRow; $row++) {
            $name = trim((string) ($grid[$row - 1][self::MONTH_TASK_NAME_COLUMN_INDEX] ?? ''));

            if ($name === '') {
                $free[] = $row;
            } else {
                $existing[$name] = $row;
            }
        }

        return [$existing, $free];
    }

    private function findTotalsRow(array $grid): int
    {
        foreach ($grid as $index => $row) {
            $label = is_string($row[0] ?? null) ? mb_strtolower($row[0]) : '';

            if (str_contains($label, 'час за день')) {
                return $index + 1;
            }
        }

        return self::MONTH_TOTALS_ROW;
    }

    private function findDateColumn(array $header, int $serial): ?int
    {
        foreach ($header as $index => $value) {
            if ($index >= self::MONTH_FIRST_DATE_COLUMN_INDEX && is_numeric($value) && (int) round((float) $value) === $serial) {
                return $index;
            }
        }

        return null;
    }

    private function lastDateColumn(array $header, int $fallback): int
    {
        $last = $fallback;

        foreach ($header as $index => $value) {
            if ($index >= self::MONTH_FIRST_DATE_COLUMN_INDEX && is_numeric($value)) {
                $last = max($last, $index);
            }
        }

        return $last;
    }

    private function findSpentColumn(array $header): ?int
    {
        foreach ($header as $index => $value) {
            if (is_string($value) && str_contains(mb_strtolower($value), 'витрачений')) {
                return $index;
            }
        }

        return null;
    }

    private function readGrid(string $spreadsheetId, string $title): array
    {
        return $this->client->request()
            ->get(SheetsClient::SHEETS_API."/{$spreadsheetId}/values/".rawurlencode("'{$title}'!A1:AZ".(self::MONTH_TOTALS_ROW + 60)), [
                'valueRenderOption' => 'UNFORMATTED_VALUE',
            ])
            ->throw()
            ->json('values') ?? [];
    }

    /**
     * Серійний номер дати в Excel/Sheets (днів від 30.12.1899) — так
     * зберігаються дати в заголовку місячного аркуша.
     */
    private function excelSerial(CarbonImmutable $date): int
    {
        return (int) CarbonImmutable::create(1899, 12, 30)->diffInDays($date->startOfDay());
    }
}
