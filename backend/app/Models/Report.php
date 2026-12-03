<?php

namespace App\Models;

use App\Jobs\GenerateYawareReport;
use App\Models\Concerns\VisibleToOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'employee_id', 'report_date', 'status', 'summary', 'tasks', 'error_message', 'generated_at',
    'empty_day', 'google_sheet_url', 'warnings', 'sheet_upload_error',
])]
class Report extends Model
{
    use VisibleToOwner;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    // Звіт свідомо не сформовано: у дні лишився час поза тасками, тож
    // працівник має спершу поправити таски в трекері. Це не збій генерації —
    // ops-моніторинг такі звіти не рахує як упалі, а ранковий прогін
    // наступного дня їх не переганяє.
    public const STATUS_BLOCKED = 'blocked';

    // summary — лише статистика дня від воркера (фронтенд показує її рядками
    // як є). Службове живе в окремих полях: empty_day — день без активності в
    // Yaware (відпустка, лікарняний), google_sheet_url — вкладка звіту,
    // warnings — список попереджень, sheet_upload_error — чому день не
    // потрапив у таблицю.

    // Тека файлів звітів у storage/app; кожен звіт — у підтеці зі своїм id.
    public const FILES_ROOT = 'reports';

    protected function casts(): array
    {
        return [
            'report_date' => 'date:Y-m-d',
            'summary' => 'array',
            'tasks' => 'array',
            'empty_day' => 'boolean',
            'warnings' => 'array',
            'generated_at' => 'datetime',
        ];
    }

    /**
     * Готовий лише формально: тасок немає (тоді немає ні файлу, ні вкладки)
     * або трекер їх не віддав, чи звіт не дійшов до Google Таблиці. Для
     * працівника це той самий несформований звіт — його треба перегенерувати.
     * День без активності в Yaware (відпустка) неповним не вважається.
     */
    public function isIncomplete(): bool
    {
        if ($this->status !== self::STATUS_COMPLETED || $this->empty_day) {
            return false;
        }

        return empty($this->tasks) || empty($this->google_sheet_url);
    }

    /**
     * Звіт готовий, але його день не потрапив у Google Таблицю через помилку
     * (а не через невимкнену інтеграцію чи день без тасок). Такі звіти
     * монітор показує адміну, а reports:sync-google доливає.
     */
    public function sheetUploadFailed(): bool
    {
        return $this->sheet_upload_error !== null;
    }

    /**
     * День без жодної таски в трекері. Знімок тасок звіту: порожній масив —
     * трекер відповів і тасок немає; null — тасок не отримано (трекер не
     * підключено або помилка), і такий день порожнім не вважається, бо його
     * стан невідомий.
     */
    public function hasNoTasks(): bool
    {
        return $this->tasks === [];
    }

    /**
     * Скидає звіт у чергу і ставить генерацію. Повторна генерація
     * ідемпотентна: дані дня перезаписуються.
     */
    public function queueGeneration(): void
    {
        dispatch($this->generationJob());
    }

    /**
     * Скидає звіт у чергу і повертає джобу генерації, не ставлячи її —
     * для тих, хто ставить кілька звітів одним пакетом.
     */
    public function generationJob(): GenerateYawareReport
    {
        $this->markPending();

        return new GenerateYawareReport($this);
    }

    public function markPending(): void
    {
        $this->update([
            'status' => self::STATUS_PENDING,
            'error_message' => null,
        ]);
    }

    /**
     * Тека файлів звіту відносно storage/app.
     */
    public function filesDirectory(): string
    {
        return self::FILES_ROOT.'/'.$this->id;
    }

    /**
     * Останній Excel звіту, поки він є на диску; null — файлу не
     * згенеровано або його вже прибрав reports:prune-files.
     */
    public function excelFile(): ?ReportFile
    {
        $file = $this->files()
            ->where('type', ReportFile::TYPE_EXCEL)
            ->latest('id')
            ->first();

        return $file && is_file($file->absolutePath()) ? $file : null;
    }

    /**
     * Адміністратор бачить усі звіти, працівник — лише свої.
     */
    public function isVisibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->employee?->user_id === $user->id;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(ReportFile::class);
    }
}
