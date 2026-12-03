<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    /** Нижня межа дати звіту: давніших днів сервіс не веде. */
    private const EARLIEST_REPORT_DATE = '2020-01-01';

    public function index(Request $request): JsonResponse
    {
        $query = Report::with('employee')
            ->withCount('files')
            ->visibleTo($request->user())
            ->latest('report_date');

        if ($request->filled('employee_id') && $request->user()->isAdmin()) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        // Порівняння по самій колонці, а не whereDate: обгортка в DATE()/strftime()
        // вимикає індекс (employee_id, report_date). Carbon зводимо до Y-m-d —
        // інакше в SQLite '2026-07-01' порівнюється з '2026-07-01 00:00:00'
        // лексикографічно і межа діапазону губиться.
        if ($request->filled('date_from')) {
            $query->where('report_date', '>=', $request->date('date_from')?->toDateString());
        }

        if ($request->filled('date_to')) {
            $query->where('report_date', '<=', $request->date('date_to')?->toDateString());
        }

        return response()->json($query->paginate(20));
    }

    public function show(Report $report): JsonResponse
    {
        Gate::authorize('view', $report);

        return response()->json([
            'data' => $report->load(['employee', 'files']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        // Звіт за день, який ще не настав (за Києвом) або якого в Yaware вже
        // немає, лише займе чергу на кілька хвилин браузерної сесії.
        $dateRules = [
            'required',
            'date_format:Y-m-d',
            'after_or_equal:'.self::EARLIEST_REPORT_DATE,
            'before_or_equal:'.now('Europe/Kyiv')->toDateString(),
        ];
        $dateMessages = [
            'report_date.before_or_equal' => 'Звіт можна сформувати лише за сьогодні або минулий день.',
            'report_date.after_or_equal' => 'Занадто давня дата звіту.',
        ];

        if ($user->isAdmin()) {
            $validated = $request->validate([
                'employee_id' => ['required', 'exists:employees,id'],
                'report_date' => $dateRules,
            ], $dateMessages);
            $employeeId = $validated['employee_id'];
        } else {
            $validated = $request->validate([
                'report_date' => $dateRules,
            ], $dateMessages);
            $employeeId = $user->employee?->id;
            abort_unless($employeeId, 403, 'До вашого акаунта не привʼязано працівника Yaware.');
        }

        $report = Report::firstOrCreate(
            [
                'employee_id' => $employeeId,
                'report_date' => $validated['report_date'],
            ],
            ['status' => Report::STATUS_PENDING],
        );

        if ($report->status === Report::STATUS_PROCESSING) {
            return response()->json([
                'message' => 'Звіт уже генерується.',
                'data' => $report->load('employee'),
            ], 409);
        }

        $report->queueGeneration();

        return response()->json(['data' => $report->load('employee')], 201);
    }

    public function download(Report $report): BinaryFileResponse
    {
        Gate::authorize('view', $report);
        abort_unless($report->files()->exists(), 404, 'Файл звіту ще не згенеровано.');

        $file = $report->excelFile();
        abort_unless(
            $file,
            404,
            'Файлу звіту вже немає на диску: файли старші за '.config('yaware.report_files_retention_days').' дн. видаляються. Перегенеруйте звіт, щоб отримати файл.',
        );

        return response()->download($file->absolutePath(), $file->original_name);
    }
}
