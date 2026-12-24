<?php

namespace Tests\Feature;

use App\Services\GoogleSheetsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Рознесення тасок по місячному аркушу для дати, якої ще немає в шапці
 * (вихідний день: місячний аркуш створюється лише з робочими днями).
 */
class GoogleSheetsMonthSyncTest extends TestCase
{
    private const SPREADSHEET_ID = 'sheet-abc';

    private const MONTH_TITLE = 'Звіт за місяць 07';

    protected function setUp(): void
    {
        parent::setUp();

        // Токен беремо з кешу — щоб тест не ходив по refresh_token у файл.
        Cache::put('google.oauth.access_token', 'test-access-token', now()->addHour());
    }

    private function serial(string $date): int
    {
        return (int) CarbonImmutable::create(1899, 12, 30)
            ->diffInDays(CarbonImmutable::parse($date)->startOfDay());
    }

    /**
     * Шапка місячного аркуша: 23.07 і 24.07 (робочі), далі 27.07 — і, після
     * вставки, колонка 25.07 між ними.
     *
     * @return array<int, array<int, mixed>>
     */
    private function grid(bool $withSaturday): array
    {
        $dates = $withSaturday
            ? ['2026-07-23', '2026-07-24', '2026-07-25', '2026-07-27']
            : ['2026-07-23', '2026-07-24', '2026-07-27'];

        $header = array_merge(
            ['№', 'Посилання на задачу', 'Задача'],
            array_map(fn (string $date) => $this->serial($date), $dates),
            ['Витрачений час на задачу'],
        );

        return [
            $header,
            [], [], [], // вільні рядки 2–4
            ['Відпрацьований час за день/за місяць'], // рядок підсумків — 5
        ];
    }

    public function test_new_date_column_is_written_with_put_not_post(): void
    {
        $gridReads = 0;

        Http::fake(function (Request $request) use (&$gridReads) {
            $url = urldecode($request->url());
            $method = $request->method();

            // Таски денної вкладки.
            if ($method === 'GET' && str_contains($url, "'25.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А']]]);
            }

            // Зведення офлайну денної вкладки — рядка «Відміна (без…)» немає.
            if ($method === 'GET' && str_contains($url, "'25.07.2026'!X1:X")) {
                return Http::response(['values' => []]);
            }

            // Перелік аркушів.
            if ($method === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            // Місячний аркуш: перше читання — без 25.07, після вставки — з нею.
            if ($method === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $this->grid(++$gridReads > 1)]);
            }

            if ($method === 'PUT' || $method === 'POST') {
                return Http::response([]);
            }

            return Http::response([], 418);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('25.07.2026', CarbonImmutable::parse('2026-07-25'));

        // Значення дати в шапку пишеться через values.update — це PUT.
        // POST за тим самим URL Google відбиває HTML-сторінкою 400.
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains(urldecode($request->url()), "'".self::MONTH_TITLE."'!F1")
            && str_contains($request->url(), 'valueInputOption=USER_ENTERED')
            && $request->data() === ['values' => [[$this->serial('2026-07-25')]]]);

        // Жодного POST на /values/<діапазон> без суфікса методу (:clear, :batchUpdate).
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST'
            && preg_match('~/values/[^/]+$~', $request->url())
            && ! str_contains($request->url(), ':'));
    }

    public function test_day_tasks_land_in_the_inserted_column(): void
    {
        $gridReads = 0;

        Http::fake(function (Request $request) use (&$gridReads) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, "'25.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А']]]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            if ($request->method() === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $this->grid(++$gridReads > 1)]);
            }

            return Http::response([]);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('25.07.2026', CarbonImmutable::parse('2026-07-25'));

        // Колонка дня очищається перед записом.
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains(urldecode($request->url()), "'".self::MONTH_TITLE."'!F2:F4:clear"));

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'values:batchUpdate')) {
                return false;
            }

            $ranges = collect($request->data()['data'])->keyBy('range')
                ->map(fn (array $entry) => $entry['values'][0][0]);

            return $ranges["'".self::MONTH_TITLE."'!C2"] === 'Таска А'
                && $ranges["'".self::MONTH_TITLE."'!H2"] === '=SUM(D2:G2)'
                && $ranges["'".self::MONTH_TITLE."'!F2"] === "='25.07.2026'!AC5";
        });
    }

    public function test_same_task_name_in_several_day_rows_is_summed(): void
    {
        $grid = $this->grid(false);

        Http::fake(function (Request $request) use ($grid) {
            $url = urldecode($request->url());

            // Таска А — дві картки за день (рядки 8 і 10), між ними таска Б.
            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А'], ['Таска Б'], ['Таска А'], ['Час разом']]]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            if ($request->method() === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $grid]);
            }

            return Http::response([]);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('24.07.2026', CarbonImmutable::parse('2026-07-24'));

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'values:batchUpdate')) {
                return false;
            }

            $ranges = collect($request->data()['data'])->keyBy('range')
                ->map(fn (array $entry) => $entry['values'][0][0]);

            return $ranges["'".self::MONTH_TITLE."'!C2"] === 'Таска А'
                && $ranges["'".self::MONTH_TITLE."'!E2"] === "='24.07.2026'!AC5+'24.07.2026'!AC7"
                && $ranges["'".self::MONTH_TITLE."'!C3"] === 'Таска Б'
                && $ranges["'".self::MONTH_TITLE."'!E3"] === "='24.07.2026'!AC6"
                && ! $ranges->has("'".self::MONTH_TITLE."'!C4");
        });
    }

    public function test_totals_cover_rows_inserted_above_them(): void
    {
        $grid = $this->grid(false);
        // Вільних рядків немає: таска в рядку 2, підсумок одразу під нею.
        $grid = [$grid[0], [2 => 'Стара таска'], $grid[4]];

        Http::fake(function (Request $request) use ($grid) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А']]]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            if ($request->method() === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $grid]);
            }

            return Http::response([]);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('24.07.2026', CarbonImmutable::parse('2026-07-24'));

        Http::assertSent(fn (Request $request) => str_contains($request->url(), ':batchUpdate')
            && ($request->data()['requests'][0]['insertDimension']['range']['startIndex'] ?? null) === 2);

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'values:batchUpdate')) {
                return false;
            }

            $ranges = collect($request->data()['data'])->keyBy('range')
                ->map(fn (array $entry) => $entry['values'][0][0]);

            // Нова таска — у вставленому рядку 3, підсумок зʼїхав у рядок 4
            // і рахує обидва рядки, а не лише старий діапазон до рядка 2.
            return $ranges["'".self::MONTH_TITLE."'!C3"] === 'Таска А'
                && $ranges["'".self::MONTH_TITLE."'!E3"] === "='24.07.2026'!AC5"
                && $ranges["'".self::MONTH_TITLE."'!D4"] === '=SUM(D2:D3)'
                && $ranges["'".self::MONTH_TITLE."'!E4"] === '=SUM(E2:E3)'
                && $ranges["'".self::MONTH_TITLE."'!F4"] === '=SUM(F2:F3)'
                && $ranges["'".self::MONTH_TITLE."'!G4"] === '=SUM(G2:G3)';
        });
    }

    public function test_cancel_rows_and_task_numbers_are_written(): void
    {
        $grid = $this->grid(false);
        $grid[2] = [2 => 'Стара таска'];

        Http::fake(function (Request $request) use ($grid) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А'], ['Час разом']]]);
            }

            // «Відміна (без пропущеного…)» — у рядку 120 денної вкладки.
            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!X1:X")) {
                $values = array_fill(0, 119, []);
                $values[] = ['Відміна (без пропущеного після робочих годин: особисте, пропущене, перерва з 9 до 18)'];

                return Http::response(['values' => $values]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            if ($request->method() === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $grid]);
            }

            return Http::response([]);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('24.07.2026', CarbonImmutable::parse('2026-07-24'));

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'values:batchUpdate')) {
                return false;
            }

            $ranges = collect($request->data()['data'])->keyBy('range')
                ->map(fn (array $entry) => $entry['values'][0][0]);
            $sheet = "'".self::MONTH_TITLE."'!";

            // Таска А — у першому вільному рядку 2, стара таска — рядок 3; № по порядку.
            return $ranges[$sheet.'C2'] === 'Таска А'
                && $ranges[$sheet.'A2'] === 1
                && $ranges[$sheet.'A3'] === 2
                // Підсумок у рядку 5, під ним відміна і підсумок з відміною.
                && $ranges[$sheet.'A6'] === 'Відміна'
                && $ranges[$sheet.'E6'] === "=-'24.07.2026'!AA120"
                && $ranges[$sheet.'G6'] === '=SUM(D6:F6)'
                && $ranges[$sheet.'A7'] === 'Загалом з відміною'
                && $ranges[$sheet.'D7'] === '=D5+D6'
                && $ranges[$sheet.'E7'] === '=E5+E6'
                && $ranges[$sheet.'G7'] === '=SUM(D7:F7)';
        });

        // Аркуш без цих рядків отримує їхнє оформлення.
        Http::assertSent(fn (Request $request) => str_contains($request->url(), ':batchUpdate')
            && ! str_contains($request->url(), 'values:batchUpdate')
            && isset($request->data()['requests'][0]['repeatCell'])
            && $request->data()['requests'][0]['repeatCell']['range']['startRowIndex'] === 5);
    }

    public function test_cancel_is_taken_from_the_total_cancel_row_of_the_new_format(): void
    {
        $grid = $this->grid(false);

        Http::fake(function (Request $request) use ($grid) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А'], ['']]]);
            }

            // Нове зведення: уся відміна в рядку 89, нижче — частини в робочі години і поза ними.
            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!X1:X")) {
                $values = array_fill(0, 88, []);
                $values[] = ['Відміна (особисте, перерва, світло, інше без коректного поясненя, пропущено)'];
                $values[] = ['Відміна (особисте, перерва, світло,  інше без кор-о поясненя, пропущено) з 9 до 18)'];
                $values[] = ['Відміна (поза робочими годинами - особисте, перева, світло, інше без кор-о поясн, пропущено)'];

                return Http::response(['values' => $values]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            if ($request->method() === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $grid]);
            }

            return Http::response([]);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('24.07.2026', CarbonImmutable::parse('2026-07-24'));

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'values:batchUpdate')) {
                return false;
            }

            $ranges = collect($request->data()['data'])->keyBy('range')
                ->map(fn (array $entry) => $entry['values'][0][0]);

            return ($ranges["'".self::MONTH_TITLE."'!E6"] ?? null) === "=-'24.07.2026'!AA89";
        });
    }

    public function test_net_total_references_the_day_net_row_and_keeps_other_days(): void
    {
        $grid = $this->grid(false);
        // 23.07 (D) вже має підсумок, 27.07 (F) — ще порожня.
        $grid[] = ['Відміна', '', '', -0.04];
        $grid[] = ['Загалом з відміною', '', '', 0.35];

        Http::fake(function (Request $request) use ($grid) {
            $url = urldecode($request->url());

            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!AA5")) {
                return Http::response(['values' => [['Таска А'], ['']]]);
            }

            // Нове зведення: уся відміна в рядку 89, нижче — частини в робочі години і поза ними.
            if ($request->method() === 'GET' && str_contains($url, "'24.07.2026'!X1:X")) {
                $values = array_fill(0, 88, []);
                $values[] = ['Відміна (особисте, перерва, світло, інше без коректного поясненя, пропущено)'];
                $values[] = ['Відміна (особисте, перерва, світло,  інше без кор-о поясненя, пропущено) з 9 до 18)'];
                $values[] = ['Відміна (поза робочими годинами - особисте, перева, світло, інше без кор-о поясн, пропущено)'];
                $values[] = ['Підсумок загального часу з відміною (особистого, перерва, світло, інше без кор. поясненя, пропущено)'];

                return Http::response(['values' => $values]);
            }

            if ($request->method() === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => self::MONTH_TITLE]],
                ]]);
            }

            if ($request->method() === 'GET' && str_contains($url, "'".self::MONTH_TITLE."'!A1:AZ")) {
                return Http::response(['values' => $grid]);
            }

            return Http::response([]);
        });

        (new GoogleSheetsService(self::SPREADSHEET_ID))
            ->syncMonthSheet('24.07.2026', CarbonImmutable::parse('2026-07-24'));

        Http::assertSent(function (Request $request) {
            if (! str_contains($request->url(), 'values:batchUpdate')) {
                return false;
            }

            $ranges = collect($request->data()['data'])->keyBy('range')
                ->map(fn (array $entry) => $entry['values'][0][0]);

            $sheet = "'".self::MONTH_TITLE."'!";

            return $ranges[$sheet.'E6'] === "=-'24.07.2026'!AA89"
                && $ranges[$sheet.'E7'] === "='24.07.2026'!AA92"
                && ! $ranges->has($sheet.'D7')
                && $ranges[$sheet.'F7'] === '=F5+F6'
                && $ranges[$sheet.'G7'] === '=SUM(D7:F7)';
        });
    }
}
