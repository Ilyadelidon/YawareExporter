<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Report;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Міграція 2026_11_11_000010 розкладає службові рядки summary по окремих
 * полях. На проді вже є звіти старого формату — тут перевіряється саме перенос.
 */
class ReportOutcomeFieldsMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_11_11_000010_add_outcome_fields_to_reports_table.php';

    public function test_legacy_summary_rows_move_into_dedicated_fields(): void
    {
        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION]);

        $employee = Employee::create(['name' => 'Працівник', 'email' => 'p@example.com', 'active' => true]);

        $legacy = fn (string $date, array $summary) => DB::table('reports')->insertGetId([
            'employee_id' => $employee->id,
            'report_date' => $date,
            'status' => Report::STATUS_COMPLETED,
            'summary' => json_encode($summary, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $complete = $legacy('2026-09-01', [
            'Загальний час' => '08:00:00',
            'Google Таблиця' => 'https://docs.google.com/spreadsheets/d/x/edit#gid=1',
            'Попередження' => "перше попередження\nдруге попередження",
        ]);
        $failed = $legacy('2026-09-02', [
            'Загальний час' => '07:00:00',
            'Попередження' => "офлайн активності відсутні.\nзвіт не вивантажено в Google Таблицю: HTTP 500:\n{\"error\": 1}",
        ]);
        $empty = $legacy('2026-09-03', [
            'Результат' => 'День без активності в Yaware — історія і Google Таблиця не оновлювались.',
        ]);

        Artisan::call('migrate', ['--path' => self::MIGRATION]);

        $report = Report::find($complete);
        $this->assertSame(['Загальний час' => '08:00:00'], $report->summary);
        $this->assertSame('https://docs.google.com/spreadsheets/d/x/edit#gid=1', $report->google_sheet_url);
        $this->assertSame(['перше попередження', 'друге попередження'], $report->warnings);
        $this->assertFalse($report->sheetUploadFailed());
        $this->assertFalse($report->empty_day);

        $report = Report::find($failed);
        $this->assertSame(['Загальний час' => '07:00:00'], $report->summary);
        $this->assertSame(['офлайн активності відсутні.'], $report->warnings);
        $this->assertSame("HTTP 500:\n{\"error\": 1}", $report->sheet_upload_error);
        $this->assertNull($report->google_sheet_url);

        $report = Report::find($empty);
        $this->assertTrue($report->empty_day);
        $this->assertNull($report->summary);
        $this->assertNull($report->warnings);
    }
}
