<?php

namespace App\Services\Google;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Низький рівень роботи з Sheets/Drive API: адреси, перелік аркушів таблиці й
 * повтор запитів, на які Google відповів тимчасовою помилкою.
 */
class SheetsClient
{
    public const SHEETS_API = 'https://sheets.googleapis.com/v4/spreadsheets';

    public const DRIVE_API = 'https://www.googleapis.com/drive/v3/files';

    public const DRIVE_UPLOAD_API = 'https://www.googleapis.com/upload/drive/v3/files';

    // Google час від часу відповідає 500 «Internal Error» на цілком коректний
    // запит і за секунди починає його ж виконувати нормально. Тому вивантаження
    // повторюється, а не падає з першої спроби.
    private const TRANSIENT_ATTEMPTS = 4;

    /** Пауза перед повтором у секундах; кожна наступна — удвічі довша. */
    private const TRANSIENT_BACKOFF_SECONDS = 3;

    /** Коди, за якими Google по суті просить просто повторити запит. */
    private const TRANSIENT_STATUSES = [408, 429, 500, 502, 503, 504];

    /**
     * Запис у велику таблицю, яку давно не відкривали: Google спершу
     * «прокидає» її — перший batchUpdate на копії плану йшов 168 с.
     */
    public const LARGE_SHEET_TIMEOUT_SECONDS = 240;

    public function __construct(private readonly GoogleAccount $account) {}

    /** Запит до API від імені підключеного акаунта. */
    public function request(): PendingRequest
    {
        return $this->account->request();
    }

    public function accessToken(): string
    {
        return $this->account->accessToken();
    }

    public static function columnLetter(int $index): string
    {
        $letter = '';
        $index++;

        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $letter = chr(65 + $remainder).$letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }

    /**
     * Повторює операцію, якщо Google відповів тимчасовою помилкою (500
     * «Internal Error», 503, 429 — вони трапляються без причини з нашого боку
     * і зникають за секунди).
     *
     * Повторюється саме вся операція, а не окремий HTTP-запит: кожна спроба
     * наново перечитує стан таблиці, тому повтор не додає другу колонку дати,
     * другий аркуш місяця чи зайві рядки — на відміну від сліпого ретраю
     * запиту insertDimension/addSheet, який не є ідемпотентним.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $operation
     * @return TResult
     */
    public function withRetries(string $description, callable $operation): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $operation();
            } catch (Throwable $exception) {
                if ($attempt >= self::TRANSIENT_ATTEMPTS || ! $this->isTransient($exception)) {
                    throw $this->describeFailure($description, $attempt, $exception);
                }

                $pause = self::TRANSIENT_BACKOFF_SECONDS * 2 ** ($attempt - 1);

                Log::warning(
                    "Google: {$description} — спроба {$attempt} невдала ({$this->failureDetails($exception)}), "
                    ."повтор через {$pause} с."
                );

                Sleep::for($pause)->seconds();
            }
        }
    }

    /**
     * Тимчасова помилка — та, що минає сама: обрив зʼєднання або 5xx/429 від
     * Google. Помилки прав, ліміту клітинок чи невалідного запиту повторювати
     * марно — вони повернуться такими ж.
     */
    private function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof ConnectionException) {
            return true;
        }

        return $exception instanceof RequestException
            && in_array($exception->response->status(), self::TRANSIENT_STATUSES, true);
    }

    /**
     * Помилка з контекстом: що саме робили, скільки разів пробували і що
     * відповів Google. Без цього в журналі лишається лише «HTTP request
     * returned status code 500» — за ним не видно ні кроку, ні endpoint.
     */
    private function describeFailure(string $description, int $attempts, Throwable $exception): RuntimeException
    {
        $tries = $attempts > 1 ? " після {$attempts} спроб" : '';

        return new RuntimeException(
            "Google: {$description} не вдалось{$tries} — {$this->failureDetails($exception)}",
            0,
            $exception,
        );
    }

    private function failureDetails(Throwable $exception): string
    {
        if (! $exception instanceof RequestException) {
            return $exception->getMessage();
        }

        $response = $exception->response;
        $message = $response->json('error.message');
        $endpoint = $this->endpointOf($response);

        return trim(sprintf(
            'HTTP %d%s%s',
            $response->status(),
            is_string($message) && $message !== '' ? " {$message}" : '',
            $endpoint ? " ({$endpoint})" : '',
        ));
    }

    /**
     * Шлях запиту, на якому впала операція, — щоб з тексту помилки одразу було
     * видно крок (copyTo, batchUpdate, upload тощо).
     */
    private function endpointOf(Response $response): ?string
    {
        try {
            $uri = $response->effectiveUri();
        } catch (Throwable) {
            return null;
        }

        return $uri ? urldecode($uri->getPath()) : null;
    }

    /**
     * Хронологічний ключ вкладки: «dd.mm.yyyy» — сама дата, місячна підсумкова
     * («Час за місяць 07») — кінець місяця, щоб нові дати вставлялись перед нею.
     * Рік місячної вкладки береться з останньої вкладки-дати перед нею.
     */
    public static function sheetSortKey(string $title, int &$year): ?CarbonImmutable
    {
        $title = trim($title);

        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $title, $matches)) {
            $year = (int) $matches[3];

            return CarbonImmutable::create($year, (int) $matches[2], (int) $matches[1]);
        }

        // «Звіт за місяць 07.2027» — рік стоїть у самій назві.
        if (preg_match('/(\d{1,2})\.(\d{4})\s*$/', $title, $matches) && (int) $matches[1] >= 1 && (int) $matches[1] <= 12) {
            return CarbonImmutable::create((int) $matches[2], (int) $matches[1])->endOfMonth();
        }

        if (preg_match('/(\d{1,2})\s*$/', $title, $matches) && (int) $matches[1] >= 1 && (int) $matches[1] <= 12) {
            return CarbonImmutable::create($year, (int) $matches[1])->endOfMonth();
        }

        return null;
    }

    /**
     * @return array<int, array{sheetId: int, index: int, title: string}>
     */
    public function sheetProperties(string $spreadsheetId): array
    {
        $sheets = $this->request()
            ->get(self::SHEETS_API."/{$spreadsheetId}", ['fields' => 'sheets.properties(sheetId,index,title)'])
            ->throw()
            ->json('sheets') ?? [];

        return array_column($sheets, 'properties');
    }
}
