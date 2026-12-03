<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Службові дані звіту жили в summary під українськими підписами («Результат»,
 * «Google Таблиця», «Попередження»), і логіка трималась на їхніх текстах:
 * невдале вивантаження шукали підрядком у попередженні. Тепер це окремі поля,
 * а в summary лишається тільки статистика дня від воркера.
 */
return new class extends Migration
{
    private const RESULT = 'Результат';

    private const GOOGLE_SHEET = 'Google Таблиця';

    private const WARNINGS = 'Попередження';

    private const UPLOAD_FAILED_MARKER = 'не вивантажено в Google Таблицю';

    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->boolean('empty_day')->default(false)->after('summary');
            $table->text('google_sheet_url')->nullable()->after('empty_day');
            // longText, а не json: на MySQL нативний JSON переставляє ключі
            // (див. міграцію 2026_09_29_000020).
            $table->longText('warnings')->nullable()->after('google_sheet_url');
            $table->text('sheet_upload_error')->nullable()->after('warnings');
        });

        DB::table('reports')->whereNotNull('summary')->orderBy('id')->each(function (object $row) {
            $summary = json_decode((string) $row->summary, true);

            if (! is_array($summary)) {
                return;
            }

            $warnings = (string) ($summary[self::WARNINGS] ?? '');
            $uploadError = null;

            // Попередження про Google додавались останніми, а текст помилки
            // буває багаторядковим — тож усе від рядка з маркером і до кінця
            // стосується невдалого вивантаження.
            $marker = mb_strpos($warnings, self::UPLOAD_FAILED_MARKER);

            if ($marker !== false) {
                $lineStart = mb_strrpos(mb_substr($warnings, 0, $marker), "\n");
                $failure = $lineStart === false ? $warnings : mb_substr($warnings, $lineStart + 1);
                $warnings = $lineStart === false ? '' : mb_substr($warnings, 0, $lineStart);
                $colon = mb_strpos($failure, ': ');
                $uploadError = trim($colon === false ? $failure : mb_substr($failure, $colon + 2)) ?: 'невідома помилка';
            }

            $lines = array_values(array_filter(array_map('trim', explode("\n", $warnings)), fn (string $line) => $line !== ''));
            $sheetUrl = $summary[self::GOOGLE_SHEET] ?? null;
            $emptyDay = array_key_exists(self::RESULT, $summary);

            unset($summary[self::RESULT], $summary[self::GOOGLE_SHEET], $summary[self::WARNINGS]);

            DB::table('reports')->where('id', $row->id)->update([
                'summary' => $summary === [] && $emptyDay ? null : json_encode($summary, JSON_UNESCAPED_UNICODE),
                'empty_day' => $emptyDay,
                'google_sheet_url' => is_string($sheetUrl) && $sheetUrl !== '' ? $sheetUrl : null,
                'warnings' => $lines === [] ? null : json_encode($lines, JSON_UNESCAPED_UNICODE),
                'sheet_upload_error' => $uploadError,
            ]);
        });
    }

    public function down(): void
    {
        DB::table('reports')->orderBy('id')->each(function (object $row) {
            $summary = json_decode((string) $row->summary, true);
            $summary = is_array($summary) ? $summary : [];
            $warnings = json_decode((string) $row->warnings, true);
            $warnings = is_array($warnings) ? $warnings : [];

            if ($row->sheet_upload_error !== null) {
                $warnings[] = 'звіт '.self::UPLOAD_FAILED_MARKER.': '.$row->sheet_upload_error;
            }

            if ($row->empty_day) {
                $summary[self::RESULT] = 'День без активності в Yaware — історія і Google Таблиця не оновлювались.';
            }

            if ($row->google_sheet_url !== null) {
                $summary[self::GOOGLE_SHEET] = $row->google_sheet_url;
            }

            if ($warnings !== []) {
                $summary[self::WARNINGS] = implode("\n", $warnings);
            }

            if ($summary !== [] || $row->summary !== null) {
                DB::table('reports')->where('id', $row->id)->update([
                    'summary' => json_encode($summary, JSON_UNESCAPED_UNICODE),
                ]);
            }
        });

        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['empty_day', 'google_sheet_url', 'warnings', 'sheet_upload_error']);
        });
    }
};
