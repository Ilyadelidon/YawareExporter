<?php

namespace App\Services\Google;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Google-акаунт сервісу: один OAuth-акаунт адміністратора на всю команду.
 *
 * Саме OAuth, а не сервісний акаунт: з травня 2025 сервісні акаунти не мають
 * власного сховища Drive («storage quota has been exceeded») і не можуть
 * створити навіть тимчасовий файл для конвертації xlsx → Google Sheets.
 */
class GoogleAccount
{
    private const DRIVE_ABOUT_API = 'https://www.googleapis.com/drive/v3/about';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    // drive.file — лише файли, створені цим застосунком (тимчасові конвертовані копії).
    private const SCOPES = 'https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/spreadsheets';

    /**
     * Чи підключено Google-акаунт (OAuth-ключі + разова авторизація) —
     * незалежно від того, чи вибрана таблиця для вивантаження.
     */
    public function isConnected(): bool
    {
        return $this->hasClientCredentials() && $this->refreshToken() !== null;
    }

    public function hasClientCredentials(): bool
    {
        return config('services.google.client_id') && config('services.google.client_secret');
    }

    /**
     * URL сторінки згоди Google для одноразової авторизації.
     */
    public function authorizationUrl(string $redirectUri, string $state): string
    {
        return self::AUTH_URL.'?'.http_build_query([
            'client_id' => config('services.google.client_id'),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => self::SCOPES,
            // offline + consent — інакше Google не видасть refresh_token повторно.
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    /**
     * Обмінює code з callback на refresh_token і зберігає його.
     */
    public function storeAuthorizationCode(string $code, string $redirectUri): void
    {
        $tokens = Http::asForm()
            ->post(self::TOKEN_URL, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'client_id' => config('services.google.client_id'),
                'client_secret' => config('services.google.client_secret'),
                'redirect_uri' => $redirectUri,
            ])
            ->throw()
            ->json();

        if (empty($tokens['refresh_token'])) {
            throw new RuntimeException('Google не повернув refresh_token — спробуйте авторизуватися ще раз.');
        }

        $tokenPath = config('services.google.token_path');
        File::ensureDirectoryExists(dirname($tokenPath));
        File::put($tokenPath, json_encode([
            'refresh_token' => $tokens['refresh_token'],
            'created_at' => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT));

        Cache::forget('google.oauth.access_token');
    }

    /**
     * Email підключеного (адмінського) Google-акаунта — його показуємо
     * користувачу як адресата доступу редактора при підключенні своєї таблиці.
     */
    public function accountEmail(): ?string
    {
        try {
            return Cache::remember('google.oauth.account_email', now()->addDay(), function () {
                return $this->request()
                    ->get(self::DRIVE_ABOUT_API, ['fields' => 'user(emailAddress)'])
                    ->throw()
                    ->json('user.emailAddress')
                    ?? throw new RuntimeException('Drive не повернув email акаунта.');
            });
        } catch (Throwable) {
            return null;
        }
    }

    public function request(): PendingRequest
    {
        return Http::withToken($this->accessToken())->acceptJson();
    }

    public function accessToken(): string
    {
        return Cache::remember('google.oauth.access_token', now()->addMinutes(50), function () {
            $refreshToken = $this->refreshToken()
                ?? throw new RuntimeException('Google-акаунт не підключено — відкрийте /google/auth і авторизуйтесь.');

            return Http::asForm()
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $refreshToken,
                    'client_id' => config('services.google.client_id'),
                    'client_secret' => config('services.google.client_secret'),
                ])
                ->throw()
                ->json('access_token');
        });
    }

    private function refreshToken(): ?string
    {
        $tokenPath = config('services.google.token_path');

        if (! $tokenPath || ! is_file($tokenPath)) {
            return null;
        }

        return json_decode((string) file_get_contents($tokenPath), true)['refresh_token'] ?? null;
    }
}
