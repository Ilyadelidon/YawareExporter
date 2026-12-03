<?php

namespace Tests\Feature;

use App\Jobs\GenerateYawareReport;
use App\Models\BitrixAccount;
use App\Models\BitrixWorkspace;
use App\Models\Employee;
use App\Models\Report;
use App\Models\User;
use App\Services\GoogleSheetsService;
use App\Services\OpsMonitor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Регресії з ревю 2026-11-11: кожен тест — баг, який був у коді до виправлення.
 */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const BITRIX_REST = 'https://team.bitrix24.ua/rest/';

    private const BITRIX_OAUTH = 'https://oauth.bitrix.info/oauth/token/';

    private function employee(string $email = 'pratsivnyk@example.com'): Employee
    {
        $user = User::factory()->create(['email' => $email]);

        return Employee::create([
            'user_id' => $user->id,
            'name' => 'Працівник',
            'email' => $email,
            'yaware_password' => 'yaware-pass',
            'active' => true,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function bitrixUser(array $accountAttributes = []): User
    {
        config()->set('services.bitrix.oauth_url', self::BITRIX_OAUTH);

        BitrixWorkspace::connect([
            'portal_url' => 'https://team.bitrix24.ua',
            'client_id' => 'local.app',
            'client_secret' => 'app-secret',
        ]);

        $user = User::factory()->create();
        $user->forceFill(['task_provider' => User::TASK_PROVIDER_BITRIX])->save();

        BitrixAccount::create($accountAttributes + [
            'user_id' => $user->id,
            'bitrix_user_id' => '7',
            'bitrix_user_name' => 'Іван Петренко',
            'client_endpoint' => self::BITRIX_REST,
            'access_token' => 'access-token',
            'refresh_token' => 'refresh-token',
            'expires_at' => now()->addHour(),
        ]);

        return $user->refresh();
    }

    public function test_bitrix_outage_during_refresh_keeps_the_account(): void
    {
        // 502 з HTML-сторінкою — збій на боці Бітрікса, а не відкликаний доступ.
        Http::fake([
            self::BITRIX_OAUTH.'*' => Http::response('<html>Bad Gateway</html>', 502),
        ]);

        $user = $this->bitrixUser(['expires_at' => now()->subMinute()]);
        Sanctum::actingAs($user);

        $this->getJson('/api/tasks?date=2026-09-03')->assertStatus(503);

        $this->assertNotNull($user->refresh()->bitrixAccount);
    }

    public function test_bitrix_token_rejected_before_expiry_is_really_refreshed(): void
    {
        Http::fake([
            self::BITRIX_OAUTH.'*' => Http::response([
                'access_token' => 'second-access',
                'refresh_token' => 'second-refresh',
                'expires_in' => 3600,
                'client_endpoint' => self::BITRIX_REST,
            ]),
            self::BITRIX_REST.'tasks.task.list' => Http::sequence()
                ->push(['error' => 'expired_token'], 401)
                ->whenEmpty(Http::response(['result' => ['tasks' => []]])),
        ]);

        // За годинником токен ще живий — портал відхилив його раніше строку.
        $user = $this->bitrixUser();
        Sanctum::actingAs($user);

        $this->getJson('/api/tasks?date=2026-09-03')->assertOk();

        $this->assertSame('second-access', $user->refresh()->bitrixAccount->access_token);
    }

    public function test_stuck_report_becomes_failed_and_can_be_regenerated(): void
    {
        Http::fake();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-07-20 09:00', 'Europe/Kyiv'));
        app(OpsMonitor::class)->recordDailyRun();

        $employee = $this->employee();
        $report = Report::create([
            'employee_id' => $employee->id,
            'report_date' => '2026-07-17',
            'status' => Report::STATUS_PROCESSING,
        ]);
        $report->forceFill(['updated_at' => now()->subHour()])->save();

        $this->artisan('ops:healthcheck')->assertSuccessful();

        $this->assertSame(Report::STATUS_FAILED, $report->refresh()->status);

        Sanctum::actingAs($employee->user);

        $this->postJson('/api/reports', ['report_date' => '2026-07-17'])->assertCreated();
        Queue::assertPushed(GenerateYawareReport::class, 1);
    }

    public function test_double_click_queues_a_single_generation(): void
    {
        Queue::fake();

        $employee = $this->employee();
        Sanctum::actingAs($employee->user);

        $this->postJson('/api/reports', ['report_date' => '2026-09-15'])->assertCreated();
        $this->postJson('/api/reports', ['report_date' => '2026-09-15'])->assertCreated();

        Queue::assertPushed(GenerateYawareReport::class, 1);
    }

    public function test_report_for_a_future_day_is_refused(): void
    {
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-09-15 12:00', 'Europe/Kyiv'));

        Sanctum::actingAs($this->employee()->user);

        $this->postJson('/api/reports', ['report_date' => '2026-09-16'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('report_date');
        $this->postJson('/api/reports', ['report_date' => '2010-01-01'])->assertStatus(422);
        $this->postJson('/api/reports', ['report_date' => '2026-09-15'])->assertCreated();

        Queue::assertPushed(GenerateYawareReport::class, 1);
    }

    public function test_stats_refuse_an_inverted_or_oversized_period(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/stats?date_from=2026-09-10&date_to=2026-09-01')->assertStatus(422);
        $this->getJson('/api/stats?date_from=2024-01-01&date_to=2026-09-01')->assertStatus(422);
        $this->getJson('/api/stats?date_from=2026-09-01&date_to=2026-09-10')->assertOk();
    }

    public function test_changing_employee_email_moves_the_account_too(): void
    {
        $employee = $this->employee('old@example.com');
        $this->employee('taken@example.com');

        Sanctum::actingAs($this->admin());

        $this->patchJson("/api/employees/{$employee->id}", ['email' => 'New@Example.com'])->assertOk();

        $this->assertSame('new@example.com', $employee->refresh()->email);
        $this->assertSame('new@example.com', $employee->user->refresh()->email);
        $this->assertSame(1, User::where('email', 'new@example.com')->count());

        // Пошта чужого акаунта — відмова, а не два акаунти з однією адресою.
        $this->patchJson("/api/employees/{$employee->id}", ['email' => 'taken@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_month_sheet_of_another_year_is_not_reused(): void
    {
        Cache::put('google.oauth.access_token', 'test-access-token', now()->addHour());

        $serial = fn (string $date) => (int) CarbonImmutable::create(1899, 12, 30)
            ->diffInDays(CarbonImmutable::parse($date)->startOfDay());

        $grid = fn (string $date) => [
            ['№', 'Посилання на задачу', 'Задача', $serial($date), 'Витрачений час на задачу'],
            [], [], [],
            ['Відпрацьований час за день/за місяць'],
        ];

        Http::fake(function (Request $request) use ($grid) {
            $url = urldecode($request->url());
            $method = $request->method();

            if ($method === 'GET' && str_contains($url, "'26.07.2027'!AA5")) {
                return Http::response(['values' => [['Таска А']]]);
            }

            // Зведення офлайну денної вкладки — без рядка відміни.
            if ($method === 'GET' && str_contains($url, "'26.07.2027'!X1:X")) {
                return Http::response(['values' => []]);
            }

            // У таблиці є лише торішній липень.
            if ($method === 'GET' && str_contains($url, 'fields=sheets.properties')) {
                return Http::response(['sheets' => [
                    ['properties' => ['sheetId' => 7, 'index' => 0, 'title' => 'Звіт за місяць 07']],
                ]]);
            }

            if ($method === 'GET' && str_contains($url, "'Звіт за місяць 07.2027'!A1:AZ")) {
                return Http::response(['values' => $grid('2027-07-26')]);
            }

            if ($method === 'GET' && str_contains($url, "'Звіт за місяць 07'!A1:AZ")) {
                return Http::response(['values' => $grid('2026-07-23')]);
            }

            if ($method === 'PUT' || $method === 'POST') {
                return Http::response(['replies' => [['addSheet' => ['properties' => ['sheetId' => 9]]]]]);
            }

            return Http::response([], 418);
        });

        (new GoogleSheetsService('sheet-id-of-the-employee-1234567890'))
            ->syncMonthSheet('26.07.2027', CarbonImmutable::parse('2027-07-26'));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && ($request->data()['requests'][0]['addSheet']['properties']['title'] ?? null) === 'Звіт за місяць 07.2027');

        // У торішній аркуш не пишеться нічого.
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET'
            && str_contains(urldecode($request->url().json_encode($request->data(), JSON_UNESCAPED_UNICODE)), "'Звіт за місяць 07'!"));
    }
}
