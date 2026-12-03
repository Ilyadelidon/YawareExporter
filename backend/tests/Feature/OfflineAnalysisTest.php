<?php

namespace Tests\Feature;

use App\Models\DailyStat;
use App\Models\Employee;
use App\Models\Report;
use App\Models\User;
use App\Services\ReportHistoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Розбір офлайн-активностей з xlsx-звіту: зберігається з history-data
 * воркера і віддається окремим запитом лише власнику дня та адміну.
 */
class OfflineAnalysisTest extends TestCase
{
    use RefreshDatabase;

    private function employee(string $email, string $role = 'employee'): Employee
    {
        $user = User::factory()->create(['email' => $email, 'role' => $role]);

        return Employee::create([
            'user_id' => $user->id,
            'name' => $email,
            'email' => $email,
            'active' => true,
        ]);
    }

    private function analysis(): array
    {
        return [
            'rows' => [
                ['name' => 'Пропущено', 'comment' => '', 'start' => '13:00:16', 'end' => '14:00:20', 'duration_seconds' => 3604, 'bucket' => 'Пропущено'],
                ['name' => 'Телефонний дзвінок', 'comment' => 'клієнт', 'start' => '15:04', 'end' => '15:05', 'duration_seconds' => 60, 'bucket' => '1хв'],
            ],
            'groups' => [
                ['name' => 'Пропущено', 'comments' => [], 'count' => 1, 'total_seconds' => 3604, 'average_seconds' => 3604],
                ['name' => 'Телефонний дзвінок', 'comments' => ['клієнт'], 'count' => 1, 'total_seconds' => 60, 'average_seconds' => 60],
            ],
            'overall' => ['count' => 2, 'total_seconds' => 3664, 'average_seconds' => 1832],
            'cancelled' => ['count' => 1, 'total_seconds' => 3604, 'average_seconds' => 3604],
            'distribution' => [['label' => '1хв', 'range' => '0:30 – 1:59', 'count' => 1, 'total_seconds' => 60, 'average_seconds' => 60]],
            'reconciliation' => ['computer_seconds' => 25000, 'activity_seconds' => 28664, 'difference_seconds' => 3664, 'pause_seconds' => 3664, 'detail_seconds' => 3664, 'missed_seconds' => 3604, 'inaccuracy_seconds' => 0, 'task_seconds' => 28664],
        ];
    }

    private function storedDay(Employee $employee): void
    {
        $report = Report::create([
            'user_id' => $employee->user_id,
            'employee_id' => $employee->id,
            'report_date' => '2026-11-06',
            'status' => Report::STATUS_COMPLETED,
        ]);

        app(ReportHistoryService::class)->store($report, [
            'stats' => ['total_seconds' => 28664, 'productive_seconds' => 20000],
            'activities' => [],
            'idle_activities' => [['Ім\'я офлайн активності'], ['Телефонний дзвінок']],
            'offline_analysis' => $this->analysis(),
        ]);
    }

    public function test_owner_gets_offline_analysis_of_the_day(): void
    {
        $mine = $this->employee('a@example.com');
        $this->storedDay($mine);

        Sanctum::actingAs($mine->user);

        $this->getJson("/api/stats/offline?employee_id={$mine->id}&date=2026-11-06")
            ->assertOk()
            ->assertJsonPath('data.analysis.overall.total_seconds', 3664)
            ->assertJsonPath('data.analysis.groups.1.comments.0', 'клієнт')
            ->assertJsonPath('data.analysis.reconciliation.missed_seconds', 3604)
            ->assertJsonPath('data.idle_activities.1.0', 'Телефонний дзвінок');
    }

    public function test_employee_cannot_read_foreign_offline_analysis(): void
    {
        $mine = $this->employee('a@example.com');
        $theirs = $this->employee('b@example.com');
        $this->storedDay($theirs);

        Sanctum::actingAs($mine->user);

        $this->getJson("/api/stats/offline?employee_id={$theirs->id}&date=2026-11-06")->assertForbidden();
    }

    public function test_month_stats_do_not_carry_offline_analysis(): void
    {
        $mine = $this->employee('a@example.com');
        $this->storedDay($mine);

        Sanctum::actingAs($mine->user);

        $this->getJson('/api/stats?date_from=2026-11-01&date_to=2026-11-30')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.offline_analysis');

        $this->assertSame(3664, DailyStat::first()->offline_analysis['overall']['total_seconds']);
    }

    public function test_day_without_analysis_returns_nulls(): void
    {
        $mine = $this->employee('a@example.com');

        Sanctum::actingAs($mine->user);

        $this->getJson("/api/stats/offline?employee_id={$mine->id}&date=2026-11-06")
            ->assertOk()
            ->assertJsonPath('data.analysis', null)
            ->assertJsonPath('data.idle_activities', null);
    }
}
