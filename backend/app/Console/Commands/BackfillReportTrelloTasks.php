<?php

namespace App\Console\Commands;

use App\Models\Report;
use App\Services\TrelloService;
use Illuminate\Console\Command;
use Throwable;

class BackfillReportTrelloTasks extends Command
{
    protected $signature = 'trello:backfill-report-tasks';

    protected $description = 'Разово заповнює знімок Trello-тасок для старих завершених звітів з legacy-дошки (TRELLO_BOARD_ID у .env)';

    public function handle(): int
    {
        // Старі звіти генерувалися саме з legacy-дошки через глобальні креди,
        // тому знімок відновлюємо з неї, а не з поточної дошки користувача.
        // Через config, а не env(): на проді конфіг закешований, і env() там
        // повертає null. Після зміни .env потрібен php artisan config:cache.
        $trello = new TrelloService(
            config('services.trello.legacy_token'),
            config('services.trello.legacy_board_id'),
        );

        if (! $trello->isConfigured()) {
            $this->error('Legacy-креди Trello відсутні: задайте TRELLO_API_TOKEN і TRELLO_BOARD_ID у .env (і оновіть config:cache) на час запуску команди.');

            return self::FAILURE;
        }

        $reports = Report::where('status', Report::STATUS_COMPLETED)
            ->whereNull('tasks')
            ->orderBy('report_date')
            ->get();

        if ($reports->isEmpty()) {
            $this->info('Звітів без знімка немає — нічого заповнювати.');

            return self::SUCCESS;
        }

        foreach ($reports as $report) {
            $date = $report->report_date->format('Y-m-d');

            try {
                $tasks = $trello->tasksForDate($date);
            } catch (Throwable $exception) {
                $this->warn("Звіт #{$report->id} ({$date}): пропущено — {$exception->getMessage()}");

                continue;
            }

            $report->update(['tasks' => $tasks]);
            $this->line("Звіт #{$report->id} ({$date}): збережено ".count($tasks).' тасок.');
        }

        return self::SUCCESS;
    }
}
